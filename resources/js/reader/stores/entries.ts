import { defineStore } from 'pinia';
import { ref } from 'vue';
import { fetchEntries, fetchSearch } from '../api/client';
import type { Entry, EntryField, ListScope, Mutation } from '../api/types';
import { listLocal, matchesScope } from '../db/entries';
import { db, getMeta } from '../db/schema';
import { uuid } from '../lib/uuid';
import { enqueue } from '../sync/outbox';
import { useNavigationStore } from './navigation';
import { useSyncStore } from './sync';
import { useUiStore } from './ui';

const PAGE_SIZE = 50;

const FLAG: Record<EntryField, 'is_read' | 'is_starred' | 'is_read_later'> = {
    read: 'is_read',
    starred: 'is_starred',
    read_later: 'is_read_later',
};

/** A mutation without its envelope (distributes over the union). */
type MutationBody<M = Mutation> = M extends Mutation
    ? Omit<M, 'id' | 'client_ts'>
    : never;

/** Only entries from the offline store know their saved searches. */
function savedSearchIdsOf(entry: Entry): number[] {
    return 'saved_search_ids' in entry
        ? (entry.saved_search_ids as number[])
        : [];
}

function sameScope(a: ListScope | null, b: ListScope): boolean {
    return (
        a !== null &&
        a.view === b.view &&
        a.feed_id === b.feed_id &&
        a.folder_id === b.folder_id &&
        a.saved_search_id === b.saved_search_id &&
        a.tag_id === b.tag_id
    );
}

/** The server's keyset cursor (App\Services\Reader\EntryCursor) for a position. */
function cursorAfter(entry: Entry): string {
    return btoa(`${entry.published_at}|${entry.id}`)
        .replace(/\+/g, '-')
        .replace(/\//g, '_')
        .replace(/=+$/, '');
}

/**
 * The currently open list. Pages come from the offline store first; once it
 * has nothing more, older entries are loaded from the server (online only).
 * Changes go to the offline store and the outbox right away. Entries marked
 * as read stay in the list until it is reloaded.
 */
export const useEntriesStore = defineStore('entries', () => {
    const navigation = useNavigationStore();
    const sync = useSyncStore();
    const ui = useUiStore();

    const scope = ref<ListScope | null>(null);
    const entries = ref<Entry[]>([]);
    const source = ref<'local' | 'remote' | 'search'>('local');
    const remoteCursor = ref<string | null>(null);
    /** Set while search results are shown instead of a list. */
    const searchQuery = ref<string | null>(null);
    const searchPage = ref(1);
    const loading = ref(false);
    const finished = ref(false);
    const failed = ref(false);
    /** The offline store has newer entries than the top of the list. */
    const hasNewer = ref(false);
    let generation = 0;

    async function open(next: ListScope, force = false): Promise<void> {
        if (!force && sameScope(scope.value, next)) {
            return;
        }

        reset();
        scope.value = next;
        await loadMore();
    }

    /** Full-text search results (online only), in relevance order. */
    async function openSearch(query: string): Promise<void> {
        if (searchQuery.value === query) {
            return;
        }

        reset();
        searchQuery.value = query;
        source.value = 'search';
        await loadMore();
    }

    function reset(): void {
        generation++;
        scope.value = null;
        searchQuery.value = null;
        searchPage.value = 1;
        entries.value = [];
        source.value = 'local';
        remoteCursor.value = null;
        finished.value = false;
        failed.value = false;
        hasNewer.value = false;
        loading.value = false;
    }

    async function loadMore(): Promise<void> {
        if (loading.value || finished.value) {
            return;
        }

        const current = generation;
        loading.value = true;
        failed.value = false;

        try {
            const page =
                searchQuery.value !== null
                    ? await loadSearchPage(searchQuery.value)
                    : scope.value === null
                      ? []
                      : source.value === 'local'
                        ? await loadLocalPage(scope.value)
                        : await loadRemotePage(scope.value);

            if (current === generation) {
                const known = new Set(entries.value.map((e) => e.id));
                entries.value.push(...page.filter((e) => !known.has(e.id)));
            }
        } catch {
            if (current === generation) {
                failed.value = true;
            }
        } finally {
            if (current === generation) {
                loading.value = false;
            }
        }
    }

    async function loadLocalPage(current: ListScope): Promise<Entry[]> {
        const last = entries.value.at(-1);
        const page = await listLocal(current, navigation.feedContext, {
            after: last,
            limit: PAGE_SIZE,
            oldestFirst: ui.order === 'oldest',
        });

        if (page.length < PAGE_SIZE) {
            // Older entries than the offline store holds exist only on the server.
            const lastSeen = page.at(-1) ?? last;
            source.value = 'remote';
            remoteCursor.value = lastSeen ? cursorAfter(lastSeen) : null;
            finished.value = !sync.online;
        }

        return page;
    }

    async function loadRemotePage(current: ListScope): Promise<Entry[]> {
        if (!sync.online) {
            finished.value = true;

            return [];
        }

        const page = await fetchEntries(current, {
            cursor: remoteCursor.value,
            order: ui.order,
        });
        remoteCursor.value = page.next_cursor;
        finished.value = page.next_cursor === null;

        return page.data;
    }

    async function loadSearchPage(query: string): Promise<Entry[]> {
        if (!sync.online) {
            finished.value = true;

            return [];
        }

        const page = await fetchSearch(query, searchPage.value);
        searchPage.value++;
        finished.value = page.next_page === null;

        return page.data;
    }

    /** After a sync: take over changed flags and notice newer entries. */
    async function refreshAfterSync(): Promise<void> {
        if (scope.value !== null && entries.value.length === 0) {
            await open(scope.value, true);

            return;
        }

        const stored = await db.entries.bulkGet(entries.value.map((e) => e.id));
        stored.forEach((row, i) => {
            if (row) {
                Object.assign(entries.value[i], {
                    is_read: row.is_read,
                    is_starred: row.is_starred,
                    is_read_later: row.is_read_later,
                    read_changed_at: row.read_changed_at,
                });
            }
        });

        if (scope.value !== null && ui.order === 'newest') {
            const [newest] = await listLocal(
                scope.value,
                navigation.feedContext,
                {
                    limit: 1,
                    oldestFirst: false,
                },
            );
            const top = entries.value[0];
            hasNewer.value =
                newest !== undefined &&
                (newest.published_at > top.published_at ||
                    (newest.published_at === top.published_at &&
                        newest.id > top.id));
        }
    }

    function find(id: number): Entry | undefined {
        return entries.value.find((e) => e.id === id);
    }

    async function queue(body: MutationBody): Promise<void> {
        await enqueue({
            id: uuid(),
            client_ts: new Date().toISOString(),
            ...body,
        } as Mutation);
        sync.flushSoon();
    }

    function adjustCounters(entry: Entry, field: EntryField, value: boolean) {
        const delta = value ? 1 : -1;

        if (field === 'read') {
            navigation.adjust('unread', -delta, entry.feed_id);
            navigation.adjustSavedSearches(savedSearchIdsOf(entry), -delta);
        } else {
            navigation.adjust(field, delta);
        }
    }

    /**
     * Works on list entries and on entries opened by deep link alike; also
     * offline, the outbox delivers the change later.
     */
    async function setFlag(
        entry: Entry,
        field: EntryField,
        value: boolean,
    ): Promise<void> {
        const key = FLAG[field];

        if (entry[key] === value) {
            return;
        }

        entry[key] = value;
        const changes: Partial<Entry> = { [key]: value };

        if (field === 'read') {
            entry.read_changed_at = new Date().toISOString();
            changes.read_changed_at = entry.read_changed_at;
        }

        adjustCounters(entry, field, value);
        await db.entries.update(entry.id, changes);
        await queue({ type: 'entry.set', entry_id: entry.id, field, value });
    }

    async function addTag(entry: Entry, name: string): Promise<void> {
        const trimmed = name.trim().slice(0, 50);
        const tagId = trimmed ? navigation.ensureTag(trimmed) : 0;

        if (tagId === 0 || entry.tag_ids.includes(tagId)) {
            return;
        }

        entry.tag_ids = [...entry.tag_ids, tagId];
        navigation.adjustTagCount(tagId, 1);
        await db.entries.update(entry.id, { tag_ids: [...entry.tag_ids] });
        await queue({ type: 'entry.tag', entry_id: entry.id, tag: trimmed });
    }

    async function removeTag(entry: Entry, tagId: number): Promise<void> {
        if (!entry.tag_ids.includes(tagId)) {
            return;
        }

        entry.tag_ids = entry.tag_ids.filter((id) => id !== tagId);
        navigation.adjustTagCount(tagId, -1);
        await db.entries.update(entry.id, { tag_ids: [...entry.tag_ids] });

        if (tagId > 0) {
            await queue({
                type: 'entry.untag',
                entry_id: entry.id,
                tag_id: tagId,
            });

            return;
        }

        // Created offline: the server does not know it yet, so drop the queued entry.tag instead.
        const name = navigation.tagName(tagId);
        await db.outbox
            .filter(
                ({ mutation }) =>
                    mutation.type === 'entry.tag' &&
                    mutation.entry_id === entry.id &&
                    mutation.tag === name,
            )
            .delete();
    }

    function toggle(entry: Entry, field: EntryField): Promise<void> {
        return setFlag(entry, field, !entry[FLAG[field]]);
    }

    async function markAllRead(olderThanDays?: number): Promise<void> {
        const current = scope.value;

        if (current === null) {
            return;
        }

        const now = new Date().toISOString();
        const cutoff =
            olderThanDays !== undefined
                ? new Date(Date.now() - olderThanDays * 86400_000).toISOString()
                : null;
        const context = navigation.feedContext;
        const applies = (e: Entry) =>
            !e.is_read &&
            matchesScope(e, current, context) &&
            (cutoff === null || e.published_at < cutoff);

        const readPerFeed = new Map<number, number>();
        await db.entries.toCollection().modify((e) => {
            if (applies(e)) {
                e.is_read = true;
                e.read_changed_at = now;
                readPerFeed.set(
                    e.feed_id,
                    (readPerFeed.get(e.feed_id) ?? 0) + 1,
                );
            }
        });
        entries.value.filter(applies).forEach((e) => {
            e.is_read = true;
            e.read_changed_at = now;
        });

        if (cutoff === null && current.saved_search_id === undefined) {
            navigation.clearUnread(navigation.feedsOfScope(current));
        } else {
            readPerFeed.forEach((count, feedId) =>
                navigation.adjust('unread', -count, feedId),
            );
        }

        if (cutoff === null && current.saved_search_id !== undefined) {
            navigation.adjustSavedSearches(
                [current.saved_search_id],
                -navigation.unreadForSavedSearch(current.saved_search_id),
            );
        }

        await queue({
            type: 'entries.mark_read',
            scope: current,
            // Entries delivered after the last sync are not on the device; leave them unread.
            max_id: (await getMeta('highWaterMark')) ?? 0,
            ...(olderThanDays !== undefined
                ? { older_than_days: olderThanDays }
                : {}),
        });
    }

    return {
        scope,
        searchQuery,
        entries,
        loading,
        finished,
        failed,
        hasNewer,
        open,
        openSearch,
        loadMore,
        refreshAfterSync,
        find,
        setFlag,
        toggle,
        addTag,
        removeTag,
        markAllRead,
    };
});
