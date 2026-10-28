import { trans } from 'laravel-vue-i18n';
import { defineStore } from 'pinia';
import { ref } from 'vue';
import { toast } from 'vue-sonner';
import { fetchEntries, sendMutations } from '../api/client';
import type { Entry, EntryField, ListScope, Mutation } from '../api/types';
import { uuid } from '../lib/uuid';
import { useNavigationStore } from './navigation';
import { useUiStore } from './ui';

const FLAG: Record<EntryField, 'is_read' | 'is_starred' | 'is_read_later'> = {
    read: 'is_read',
    starred: 'is_starred',
    read_later: 'is_read_later',
};

/** A mutation without its envelope (distributes over the union). */
type MutationBody<M = Mutation> = M extends Mutation
    ? Omit<M, 'id' | 'client_ts'>
    : never;

function sameScope(a: ListScope | null, b: ListScope): boolean {
    return (
        a !== null &&
        a.view === b.view &&
        a.feed_id === b.feed_id &&
        a.folder_id === b.folder_id
    );
}

/**
 * The currently open list. Changes are applied optimistically and sent right
 * away; phase 3 routes them through the offline outbox instead.
 * Entries marked as read stay in the list until it is reloaded.
 */
export const useEntriesStore = defineStore('entries', () => {
    const navigation = useNavigationStore();
    const ui = useUiStore();

    const scope = ref<ListScope | null>(null);
    const entries = ref<Entry[]>([]);
    const cursor = ref<string | null>(null);
    const highWaterMark = ref(0);
    const loading = ref(false);
    const finished = ref(false);
    const failed = ref(false);
    let generation = 0;

    async function open(next: ListScope, force = false): Promise<void> {
        if (!force && sameScope(scope.value, next)) {
            return;
        }

        generation++;
        scope.value = next;
        entries.value = [];
        cursor.value = null;
        highWaterMark.value = 0;
        finished.value = false;
        loading.value = false;
        await loadMore();
    }

    async function loadMore(): Promise<void> {
        if (loading.value || finished.value || scope.value === null) {
            return;
        }

        const current = generation;
        const isFirstPage = entries.value.length === 0;
        loading.value = true;
        failed.value = false;

        try {
            const page = await fetchEntries(scope.value, {
                cursor: cursor.value,
                order: ui.order,
            });

            if (current !== generation) {
                return;
            }

            if (isFirstPage) {
                // Mark-all-read must not touch entries delivered after the list was loaded.
                highWaterMark.value = page.high_water_mark;
            }

            entries.value.push(...page.data);
            cursor.value = page.next_cursor;
            finished.value = page.next_cursor === null;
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

    function find(id: number): Entry | undefined {
        return entries.value.find((e) => e.id === id);
    }

    async function send(body: MutationBody): Promise<boolean> {
        try {
            const result = await sendMutations([
                {
                    id: uuid(),
                    client_ts: new Date().toISOString(),
                    ...body,
                } as Mutation,
            ]);
            navigation.applyCounts(result.counts);

            return true;
        } catch {
            toast.error(trans('The change could not be saved.'));

            return false;
        }
    }

    function adjustCounters(entry: Entry, field: EntryField, value: boolean) {
        const delta = value ? 1 : -1;

        if (field === 'read') {
            navigation.adjust('unread', -delta, entry.feed_id);
        } else {
            navigation.adjust(field, delta);
        }
    }

    /**
     * Works on list entries and on entries opened by deep link alike.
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
        adjustCounters(entry, field, value);

        const saved = await send({
            type: 'entry.set',
            entry_id: entry.id,
            field,
            value,
        });

        if (!saved) {
            entry[key] = !value;
            adjustCounters(entry, field, !value);
        }
    }

    function toggle(entry: Entry, field: EntryField): Promise<void> {
        return setFlag(entry, field, !entry[FLAG[field]]);
    }

    async function markAllRead(olderThanDays?: number): Promise<void> {
        if (scope.value === null) {
            return;
        }

        const cutoff =
            olderThanDays !== undefined
                ? Date.now() - olderThanDays * 86400_000
                : Infinity;
        const affected = entries.value.filter(
            (e) => !e.is_read && new Date(e.published_at).getTime() < cutoff,
        );
        affected.forEach((e) => (e.is_read = true));

        const saved = await send({
            type: 'entries.mark_read',
            scope: scope.value,
            max_id: highWaterMark.value,
            ...(olderThanDays !== undefined
                ? { older_than_days: olderThanDays }
                : {}),
        });

        if (!saved) {
            affected.forEach((e) => (e.is_read = false));
        }
    }

    return {
        scope,
        entries,
        loading,
        finished,
        failed,
        open,
        loadMore,
        find,
        setFlag,
        toggle,
        markAllRead,
    };
});
