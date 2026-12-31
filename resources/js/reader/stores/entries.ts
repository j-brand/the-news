import { trans } from 'laravel-vue-i18n';
import { defineStore } from 'pinia';
import { ref, toRaw } from 'vue';
import { fetchEntries, fetchSearch } from '../api/client';
import type {
    Bootstrap,
    Entry,
    EntryField,
    Feedback,
    ListScope,
    Mutation,
    SearchFilters,
} from '../api/types';
import { inMyFeed, listLocal, matchesScope } from '../db/entries';
import { db, getMeta } from '../db/schema';
import type { StoredEntry } from '../db/schema';
import { toast } from 'vue-sonner';
import { MAX_LINK_LENGTH } from '../lib/share';
import { offerUndo } from '../lib/undo';
import { uuid } from '../lib/uuid';
import { enqueue, hasUnsentMarkRead, UNDO_MS, withdraw } from '../sync/outbox';
import { useNavigationStore } from './navigation';
import { useSyncStore } from './sync';
import { IMPORTANT_RELEVANCE, useUiStore } from './ui';

const PAGE_SIZE = 50;
/** At a gap the device can fill the list itself, so it does not wait long for the server. */
const GAP_TIMEOUT_MS = 5000;
/** How long lists then go without the server at a gap. */
const GAP_RETRY_MS = 60_000;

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

/**
 * Lists the offline store holds completely, newest first up to its limits;
 * anything else (all, read included, tags) has gaps locally.
 */
export function completeLocally(scope: ListScope): boolean {
    return (
        (scope.view === 'unread' ||
            scope.view === 'starred' ||
            scope.view === 'later') &&
        scope.tag_id === undefined
    );
}

function sameScope(a: ListScope | null, b: ListScope): boolean {
    return (
        a !== null &&
        a.view === b.view &&
        a.feed_id === b.feed_id &&
        a.folder_id === b.folder_id &&
        a.saved_search_id === b.saved_search_id &&
        a.tag_id === b.tag_id &&
        a.my_feed === b.my_feed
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
    const searchFilters = ref<SearchFilters>({});
    const searchPage = ref(1);
    const loading = ref(false);
    const finished = ref(false);
    const failed = ref(false);
    /** The offline store has newer entries than the top of the list. */
    const hasNewer = ref(false);
    let generation = 0;
    /** Show what is on the device, even with gaps: the server does not answer. */
    let skipMissing = false;
    /** Until then (ms), new lists do not wait for the server either. */
    let gapsUntil = 0;
    /** The device holds articles behind the gap where the list went on at the server. */
    let moreOnDevice = false;
    /** The high-water mark the open list was built from (see markAllRead()). */
    let markWhenOpened: Promise<number | undefined> =
        Promise.resolve(undefined);

    function minRelevance(): number | undefined {
        return ui.importantOnly ? IMPORTANT_RELEVANCE : undefined;
    }

    async function open(next: ListScope, force = false): Promise<void> {
        if (!force && sameScope(scope.value, next)) {
            return;
        }

        reset();
        scope.value = next;
        markWhenOpened = getMeta('highWaterMark');

        // Lists the offline store does not hold completely come from the server while online.
        if (!completeLocally(next) && sync.online) {
            source.value = 'remote';
        }

        await loadMore();
    }

    /** Full-text search results (online only), in relevance order. */
    async function openSearch(
        query: string,
        filters: SearchFilters = {},
    ): Promise<void> {
        if (
            searchQuery.value === query &&
            JSON.stringify(searchFilters.value) === JSON.stringify(filters)
        ) {
            return;
        }

        reset();
        searchQuery.value = query;
        searchFilters.value = filters;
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
        skipMissing = Date.now() < gapsUntil;
        moreOnDevice = false;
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
        const opened = generation;
        const stopAtMissing = sync.online && !skipMissing;
        let gap = false;
        const last = entries.value.at(-1);
        const options = {
            oldestFirst: ui.order === 'oldest',
            minRelevance: minRelevance(),
        };

        if (!stopAtMissing) {
            markWhenOpened = markBeforeGaps(markWhenOpened);
        }

        const page = await listLocal(current, navigation.feedContext, {
            ...options,
            after: last,
            limit: PAGE_SIZE,
            onMissing: stopAtMissing ? () => (gap = true) : undefined,
        });
        const lastSeen = page.at(-1) ?? last;
        const behindGap = gap
            ? await listLocal(current, navigation.feedContext, {
                  ...options,
                  after: lastSeen,
                  limit: 1,
              })
            : [];

        if (opened !== generation) {
            return [];
        }

        moreOnDevice = behindGap.length > 0;

        if (page.length < PAGE_SIZE) {
            // Older entries than the offline store holds exist only on the server, as do
            // those whose content is still being fetched.
            source.value = 'remote';
            remoteCursor.value = lastSeen ? cursorAfter(lastSeen) : null;
            finished.value = !sync.online;
        } else {
            source.value = 'local';
        }

        return page;
    }

    /**
     * A list that skips articles still being fetched was not built from
     * everything up to the high-water mark: "mark all as read" must not
     * reach the ones it does not show.
     */
    async function markBeforeGaps(
        mark: Promise<number | undefined>,
    ): Promise<number | undefined> {
        const [known, incomplete] = await Promise.all([
            mark,
            getMeta('incomplete'),
        ]);

        return incomplete === undefined
            ? known
            : Math.min(known ?? incomplete.mark, incomplete.mark);
    }

    async function loadRemotePage(current: ListScope): Promise<Entry[]> {
        const opened = generation;
        let failure: unknown = null;

        if (sync.online) {
            try {
                const page = await fetchEntries(current, {
                    cursor: remoteCursor.value,
                    order: ui.order,
                    minRelevance: minRelevance(),
                    timeoutMs: moreOnDevice ? GAP_TIMEOUT_MS : undefined,
                });

                if (opened !== generation) {
                    return [];
                }

                remoteCursor.value = page.next_cursor;
                finished.value = page.next_cursor === null;

                return await withLocalFlags(page.data, current);
            } catch (error) {
                failure = error;
            }
        }

        if (opened !== generation) {
            return [];
        }

        // Without the server: go on with what the device holds, even with gaps.
        let rest: Entry[] = [];

        if (completeLocally(current)) {
            skipMissing = true;
            rest = await loadLocalPage(current);

            if (failure !== null && rest.length > 0) {
                gapsUntil = Date.now() + GAP_RETRY_MS;
            }
        }

        if (opened === generation && rest.length === 0) {
            if (failure !== null) {
                // "Retry" asks again, also when the connection broke meanwhile.
                finished.value = false;

                throw failure;
            }

            finished.value = true;
        }

        return rest;
    }

    /**
     * Server rows with the device's flags where it has the entry: those may
     * carry changes the server has not received yet, also those that take an
     * entry out of the list.
     */
    async function withLocalFlags(
        rows: Entry[],
        current: ListScope,
    ): Promise<Entry[]> {
        const local = new Map(
            (await db.entries.bulkGet(rows.map((e) => e.id)))
                .filter((e) => e !== undefined)
                .map((e) => [e.id, e]),
        );
        // With "mark all as read" not sent yet, the server still lists everything it
        // covers: dropping that would load page after page for an empty list.
        const markUnsent = await hasUnsentMarkRead();
        const left = (e: Entry) =>
            (current.view === 'unread' && e.is_read && !markUnsent) ||
            (current.view === 'starred' && !e.is_starred) ||
            (current.view === 'later' && !e.is_read_later);

        return rows.flatMap((row) => {
            const stored = local.get(row.id);

            if (stored && left(stored)) {
                return [];
            }

            return stored
                ? {
                      ...row,
                      is_read: stored.is_read,
                      is_starred: stored.is_starred,
                      is_read_later: stored.is_read_later,
                      read_changed_at: stored.read_changed_at,
                      tag_ids: stored.tag_ids ?? row.tag_ids,
                      feedback: stored.feedback ?? null,
                  }
                : row;
        });
    }

    async function loadSearchPage(query: string): Promise<Entry[]> {
        if (!sync.online) {
            finished.value = true;

            return [];
        }

        const opened = generation;
        const page = await fetchSearch(
            query,
            searchPage.value,
            searchFilters.value,
        );

        if (opened !== generation) {
            return [];
        }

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

        const current = generation;
        const listed = [...entries.value];
        const stored = await db.entries.bulkGet(listed.map((e) => e.id));

        // Another list was opened meanwhile.
        if (current !== generation) {
            return;
        }

        stored.forEach((row, i) => {
            if (row) {
                Object.assign(listed[i], {
                    is_read: row.is_read,
                    is_starred: row.is_starred,
                    is_read_later: row.is_read_later,
                    read_changed_at: row.read_changed_at,
                    feedback: row.feedback ?? null,
                    // Ratings arrive minutes after the entry.
                    relevance: row.relevance ?? null,
                    topic: row.topic ?? null,
                    ai_summary: row.ai_summary ?? null,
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
                    minRelevance: minRelevance(),
                },
            );
            const top = entries.value[0];

            if (current !== generation || top === undefined) {
                return;
            }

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

    function mutation(body: MutationBody): Mutation {
        return {
            id: uuid(),
            client_ts: new Date().toISOString(),
            ...body,
        } as Mutation;
    }

    /**
     * Stores a local change together with its outbox entry (one transaction:
     * either both or neither). Returns false, after telling the user, when
     * nothing could be stored; the caller then undoes its in-memory change.
     */
    async function commit(write: () => Promise<unknown>): Promise<boolean> {
        try {
            await db.transaction('rw', db.entries, db.outbox, db.meta, write);
            sync.flushSoon();

            return true;
        } catch (error) {
            console.warn('Could not store a change', error);
            toast.error(trans('The change could not be saved.'));

            return false;
        }
    }

    function adjustCounters(entry: Entry, field: EntryField, value: boolean) {
        const delta = value ? 1 : -1;

        if (field === 'read') {
            navigation.adjust('unread', -delta, entry.feed_id);
            navigation.adjustSavedSearches(savedSearchIdsOf(entry), -delta);
            if (inMyFeed(entry, navigation.feedContext)) {
                navigation.adjustMyFeed(-delta);
            }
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

        const previousChangedAt = entry.read_changed_at;
        entry[key] = value;
        const changes: Partial<Entry> = { [key]: value };

        if (field === 'read') {
            entry.read_changed_at = new Date().toISOString();
            changes.read_changed_at = entry.read_changed_at;
        }

        adjustCounters(entry, field, value);

        const stored = await commit(async () => {
            await db.entries.update(entry.id, changes);
            await enqueue(
                mutation({
                    type: 'entry.set',
                    entry_id: entry.id,
                    field,
                    value,
                }),
            );
        });

        if (!stored) {
            entry[key] = !value;
            entry.read_changed_at = previousChangedAt;
            adjustCounters(entry, field, !value);
        }
    }

    /**
     * "More / less like this": Claude takes the latest verdicts into account
     * when rating new articles. null takes the verdict back.
     */
    async function setFeedback(
        entry: Entry,
        value: Feedback | null,
    ): Promise<void> {
        const previous = entry.feedback ?? null;

        if (previous === value) {
            return;
        }

        entry.feedback = value;

        const stored = await commit(async () => {
            await db.entries.update(entry.id, { feedback: value });
            await enqueue(
                mutation({
                    type: 'entry.feedback',
                    entry_id: entry.id,
                    feedback: value,
                }),
            );
        });

        if (!stored) {
            entry.feedback = previous;
        } else if (value !== null) {
            // The effect only shows on articles still to come.
            toast.success(
                value === 1
                    ? trans('Noted: similar new articles will rank higher.')
                    : trans('Noted: similar new articles will rank lower.'),
            );
        }
    }

    /** Sets the verdict, or takes it back when it is already set. */
    function toggleFeedback(entry: Entry, value: Feedback): Promise<void> {
        return setFeedback(entry, entry.feedback === value ? null : value);
    }

    async function addTag(entry: Entry, name: string): Promise<void> {
        const trimmed = name.trim().slice(0, 50);
        const tagId = trimmed ? navigation.ensureTag(trimmed) : 0;

        if (tagId === 0 || entry.tag_ids.includes(tagId)) {
            return;
        }

        const tagIds = [...entry.tag_ids, tagId];
        const stored = await commit(async () => {
            await db.entries.update(entry.id, { tag_ids: tagIds });
            await enqueue(
                mutation({
                    type: 'entry.tag',
                    entry_id: entry.id,
                    tag: trimmed,
                }),
            );
        });

        if (stored) {
            entry.tag_ids = tagIds;
            navigation.adjustTagCount(tagId, 1);
        }
    }

    async function removeTag(entry: Entry, tagId: number): Promise<void> {
        if (!entry.tag_ids.includes(tagId)) {
            return;
        }

        const tagIds = entry.tag_ids.filter((id) => id !== tagId);
        const name = navigation.tagName(tagId) ?? '';

        const stored = await commit(async () => {
            await db.entries.update(entry.id, { tag_ids: tagIds });

            if (tagId > 0) {
                await enqueue(
                    mutation({
                        type: 'entry.untag',
                        entry_id: entry.id,
                        tag_id: tagId,
                    }),
                );

                return;
            }

            // Created on this device: drop the queued entry.tag if it was not sent
            // yet, otherwise remove it by name (the device never learned its id).
            const dropped = await db.outbox
                .filter(
                    ({ mutation: queued }) =>
                        queued.type === 'entry.tag' &&
                        queued.entry_id === entry.id &&
                        queued.tag === name,
                )
                .delete();

            if (dropped === 0) {
                await enqueue(
                    mutation({
                        type: 'entry.untag',
                        entry_id: entry.id,
                        tag: name,
                    }),
                );
            }
        });

        if (stored) {
            entry.tag_ids = tagIds;
            navigation.adjustTagCount(tagId, -1);
        }
    }

    /**
     * "Read later" for any link; queued, so it also works offline. The entry
     * appears with the next sync.
     */
    async function saveLink(url: string, title: string): Promise<boolean> {
        if (url.length > MAX_LINK_LENGTH) {
            toast.error(trans('This link is too long to be saved.'));

            return false;
        }

        const stored = await commit(() =>
            enqueue(
                mutation({ type: 'link.save', url, title: title || undefined }),
            ),
        );

        if (stored) {
            toast.success(trans('Saved for later.'));
        }

        return stored;
    }

    let closeSwipeUndo: () => void = () => {};

    /** For swipes on a row, which happen by accident: tells what changed and offers to undo it. */
    async function toggleWithUndo(
        entry: Entry,
        field: 'read' | 'starred',
    ): Promise<void> {
        const value = !entry[FLAG[field]];
        await setFlag(entry, field, value);

        if (entry[FLAG[field]] !== value) {
            return;
        }

        const messages = {
            read: value ? trans('Marked as read.') : trans('Marked as unread.'),
            starred: value
                ? trans('Added to starred.')
                : trans('Removed from starred.'),
        };

        // Only the latest swipe, or a quick series would pile up messages.
        closeSwipeUndo();
        closeSwipeUndo = offerUndo(
            messages[field],
            () => void setFlag(find(entry.id) ?? entry, field, !value),
        );
    }

    function toggle(entry: Entry, field: EntryField): Promise<void> {
        return setFlag(entry, field, !entry[FLAG[field]]);
    }

    let marking = false;
    let closeMarkUndo: () => void = () => {};
    /** What was marked last and can still be undone. */
    let undoable: { key: string; until: number } | null = null;

    /**
     * Marks the open list as read. Held back for a few seconds, so one tap
     * needs no confirmation: "Undo" withdraws it before anything is sent.
     */
    async function markAllRead(olderThanDays?: number): Promise<void> {
        // A double tap must not queue it twice: undoing one would leave the other.
        if (marking) {
            return;
        }

        marking = true;

        try {
            await markOpenListRead(olderThanDays);
        } finally {
            marking = false;
        }
    }

    async function markOpenListRead(olderThanDays?: number): Promise<void> {
        const current = scope.value === null ? null : { ...toRaw(scope.value) };

        if (current === null) {
            return;
        }

        const now = new Date().toISOString();
        const cutoff =
            olderThanDays !== undefined
                ? new Date(Date.now() - olderThanDays * 86400_000).toISOString()
                : null;
        const context = navigation.feedContext;
        // Synced after the list was opened: the user has not seen them there ("New
        // articles"). Unknown only when the list was opened before the first sync.
        const highWaterMark =
            (await markWhenOpened) ?? (await getMeta('highWaterMark')) ?? 0;
        const key = JSON.stringify([current, highWaterMark, olderThanDays]);

        if (undoable?.key === key && Date.now() < undoable.until) {
            return;
        }

        const shown = new Set(entries.value.map((e) => e.id));
        const isLate = (e: Entry) => sync.arrivedSince(e.id, highWaterMark);
        const applies = (e: Entry) =>
            !e.is_read &&
            matchesScope(e, current, context) &&
            (cutoff === null || e.published_at < cutoff) &&
            // Older ones among them may have been paged into the list since.
            (!isLate(e) || shown.has(e.id));
        /** Changed entries with their previous read_changed_at. */
        const changed = new Map<number, string | null>();
        const readPerFeed = new Map<number, number>();
        const late: number[] = [];
        /** Unread ones the list did not show, per feed. */
        const remaining = new Map<number, number>();
        let readInMyFeed = 0;
        const openedAs = generation;
        const seqs: number[] = [];

        // The visible rows first: writing thousands of entries takes a moment on a phone.
        const visible = new Map(
            entries.value
                .filter(applies)
                .map((e) => [e.id, e.read_changed_at] as const),
        );
        setVisibleRead(visible, now);

        const stored = await commit(async () => {
            await db.entries.filter(applies).modify((e) => {
                changed.set(e.id, e.read_changed_at);
                readPerFeed.set(
                    e.feed_id,
                    (readPerFeed.get(e.feed_id) ?? 0) + 1,
                );
                readInMyFeed += inMyFeed(e, context) ? 1 : 0;
                e.is_read = true;
                e.read_changed_at = now;

                if (isLate(e)) {
                    late.push(e.id);
                }
            });

            await db.entries
                .filter((e) => !e.is_read && matchesScope(e, current, context))
                .each((e) => {
                    remaining.set(
                        e.feed_id,
                        (remaining.get(e.feed_id) ?? 0) + 1,
                    );
                });

            // Beyond max_id, so one by one.
            for (const id of late) {
                seqs.push(
                    await enqueue(
                        mutation({
                            type: 'entry.set',
                            entry_id: id,
                            field: 'read',
                            value: true,
                        }),
                        { undoable: true },
                    ),
                );
            }

            const seq = await enqueue(
                mutation({
                    type: 'entries.mark_read',
                    scope: current,
                    max_id: highWaterMark,
                    ...(olderThanDays !== undefined
                        ? { older_than_days: olderThanDays }
                        : {}),
                }),
                { undoable: true },
            );
            seqs.push(seq);
        });

        if (!stored) {
            restoreVisible(visible, now);

            return;
        }

        // Again: a sync that finished meanwhile may have put the old flags back.
        setVisibleRead(visible, now);

        const countsBefore = snapshotCounts();

        // Everything unread of these feeds is gone only for the plain unread lists.
        const clearsFeeds =
            cutoff === null &&
            (current.view === 'all' || current.view === 'unread') &&
            current.saved_search_id === undefined &&
            current.tag_id === undefined &&
            !current.my_feed;

        // Approximate (only entries on this device); the next sync brings the real number.
        navigation.adjustMyFeed(-readInMyFeed);

        if (clearsFeeds) {
            navigation.clearUnread(navigation.feedsOfScope(current));
            remaining.forEach((count, feedId) =>
                navigation.adjust('unread', count, feedId),
            );
        } else {
            readPerFeed.forEach((count, feedId) =>
                navigation.adjust('unread', -count, feedId),
            );
        }

        if (cutoff === null && current.saved_search_id !== undefined) {
            navigation.adjustSavedSearches(
                [current.saved_search_id],
                [...remaining.values()].reduce((a, b) => a + b, 0) -
                    navigation.unreadForSavedSearch(current.saved_search_id),
            );
        }

        const countsAfter = snapshotCounts();

        // Only the latest: undoing an earlier one would not bring back what both cover.
        closeMarkUndo();
        closeMarkUndo = offerUndo(trans('Marked as read.'), () => void undo());
        undoable = { key, until: Date.now() + UNDO_MS };

        async function undo(): Promise<void> {
            let withdrawn = false;
            let kept: StoredEntry[] = [];
            const restored = await commit(async () => {
                withdrawn = await withdraw(seqs);

                if (withdrawn) {
                    kept = await db.entries
                        .where('id')
                        .anyOf([...changed.keys()])
                        .filter((e) => e.read_changed_at !== now)
                        .toArray();
                    await db.entries
                        .where('id')
                        .anyOf([...changed.keys()])
                        // Changed again in the meantime: that change stays.
                        .filter((e) => e.read_changed_at === now)
                        .modify((e) => {
                            e.is_read = false;
                            e.read_changed_at = changed.get(e.id) ?? null;
                        });
                }
            });

            if (!restored) {
                return;
            }

            if (!withdrawn) {
                toast.error(trans('This can no longer be undone.'));

                return;
            }

            undoable = null;
            restoreVisible(new Map([...changed, ...visible]), now);
            navigation.restoreCounts(countsBefore, countsAfter);

            // Counted when the user changed them, so not once more.
            for (const e of kept) {
                navigation.adjust('unread', -1, e.feed_id);
                navigation.adjustMyFeed(inMyFeed(e, context) ? -1 : 0);

                if (cutoff === null && current?.saved_search_id !== undefined) {
                    navigation.adjustSavedSearches(
                        [current.saved_search_id],
                        -1,
                    );
                }
            }

            // Another list was opened meanwhile, without the restored articles.
            if (generation !== openedAs && scope.value !== null) {
                await open(scope.value, true);
            }
        }
    }

    function snapshotCounts(): Bootstrap['counts'] {
        return JSON.parse(
            JSON.stringify(navigation.counts),
        ) as Bootstrap['counts'];
    }

    function setVisibleRead(
        ids: Map<number, string | null>,
        changedAt: string,
    ): void {
        entries.value.forEach((e) => {
            if (ids.has(e.id)) {
                e.is_read = true;
                e.read_changed_at = changedAt;
            }
        });
    }

    /** Back to unread, unless changed again since `changedAt`. */
    function restoreVisible(
        previous: Map<number, string | null>,
        changedAt: string,
    ): void {
        entries.value.forEach((e) => {
            if (previous.has(e.id) && e.read_changed_at === changedAt) {
                e.is_read = false;
                e.read_changed_at = previous.get(e.id) ?? null;
            }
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
        toggleWithUndo,
        setFeedback,
        toggleFeedback,
        addTag,
        removeTag,
        saveLink,
        markAllRead,
    };
});
