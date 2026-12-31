import { useDocumentVisibility, useIntervalFn, useOnline } from '@vueuse/core';
import { defineStore } from 'pinia';
import { trans } from 'laravel-vue-i18n';
import { ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import {
    ApiError,
    fetchEntryBatch,
    fetchSync,
    onSessionExpired,
    sendMutations,
    xsrfToken,
} from '../api/client';
import {
    applyStates,
    idsWithoutContent,
    prune,
    storeContent,
} from '../db/entries';
import { db, getMeta, setMeta } from '../db/schema';
import { imageUrls, prefetchOrder } from '../lib/content';
import { isServiceWorkerActive, requestBackgroundSync } from '../lib/pwa';
import {
    flushOutbox,
    hasUnsentMarkRead,
    holdsExpired,
    pendingCount,
    pendingEntryIds,
    releaseHolds,
} from '../sync/outbox';
import { useNavigationStore } from './navigation';
import { useUiStore } from './ui';

/** Images prefetched for offline reading stop at this storage usage. */
const IMAGE_BUDGET_BYTES = 300 * 1024 * 1024;
const SYNC_INTERVAL_MS = 5 * 60 * 1000;
const CONTENT_BATCH_SIZE = 100;

type NetworkInformation = { type?: string };

/**
 * Offline sync: send the outbox first, then pull changed states, fetch the
 * content of new entries, prune the store and prefetch images.
 *
 * Runs on start, when the app becomes visible or comes online, every five
 * minutes, and (outbox only) shortly after each local change.
 */
export const useSyncStore = defineStore('sync', () => {
    const navigation = useNavigationStore();
    const ui = useUiStore();
    const online = useOnline();
    const visibility = useDocumentVisibility();

    const running = ref(false);
    const failed = ref(false);
    const sessionExpired = ref(false);
    const lastSyncAt = ref<string | null>(null);
    const pending = ref(0);
    const storedEntries = ref(0);
    const storage = ref<{ usage: number; persisted: boolean } | null>(null);

    const syncedListeners = new Set<() => void>();
    /** Waiting in refresh() for the first new articles. */
    let refreshing: (() => void)[] = [];
    let queue: Promise<unknown> = Promise.resolve();
    let currentSync: Promise<void> | null = null;
    let flushTimer: ReturnType<typeof setTimeout> | undefined;
    let prefetching = false;
    /** Entries pulled in this session => high-water mark before that pull. */
    const arrivals = new Map<number, number>();

    /** Whether an entry reached the device after the given high-water mark was current. */
    function arrivedSince(id: number, highWaterMark: number): boolean {
        return (arrivals.get(id) ?? -1) >= highWaterMark;
    }

    /** Runs jobs one after another, so a flush never overlaps a sync. */
    function exclusive<T>(job: () => Promise<T>): Promise<T> {
        const run = queue.then(job, job);
        queue = run.catch(() => {});

        return run;
    }

    function onSynced(listener: () => void): void {
        syncedListeners.add(listener);
    }

    function notifySynced(): void {
        syncedListeners.forEach((listener) => listener());
        refreshing.forEach((resolve) => resolve());
        refreshing = [];
    }

    /** Syncs, and resolves as soon as the first new articles can be read. */
    function refresh(): Promise<void> {
        const readable = new Promise<void>((resolve) =>
            refreshing.push(resolve),
        );

        return Promise.race([sync(), readable]);
    }

    async function init(): Promise<void> {
        onSessionExpired(() => (sessionExpired.value = true));
        lastSyncAt.value = (await getMeta('lastSyncAt')) ?? null;
        const incomplete = await getMeta('incomplete');
        incomplete?.ids.forEach((id) => arrivals.set(id, incomplete.mark));
        await refreshStatus();

        watch(online, (isOnline) => isOnline && void sync());
        watch(visibility, (state) => {
            if (state === 'visible') {
                void sync();
            } else if (pending.value > 0) {
                // The app may be closed next, e.g. with a change still held for "Undo".
                void requestBackgroundSync();
            }
        });
        useIntervalFn(() => {
            if (visibility.value === 'visible') {
                void sync();
            }
        }, SYNC_INTERVAL_MS);

        void sync();
    }

    /** Sends the outbox right away (e.g. before logging out). */
    async function flushNow(): Promise<void> {
        clearTimeout(flushTimer);
        await releaseHolds();
        await exclusive(flush);
    }

    function sync(): Promise<void> {
        currentSync ??= exclusive(run).finally(() => (currentSync = null));

        return currentSync;
    }

    /** Send queued changes soon (debounced), without a full pull. */
    function flushSoon(): void {
        clearTimeout(flushTimer);
        flushTimer = setTimeout(() => void exclusive(flush), 800);
        void refreshStatus();
    }

    async function flush(): Promise<void> {
        if (!online.value) {
            await requestBackgroundSync();

            return;
        }

        try {
            await sendOutbox();
        } catch (error) {
            handleError(error);
            await requestBackgroundSync();
        } finally {
            await refreshStatus();
        }
    }

    async function run(): Promise<void> {
        if (!online.value) {
            return;
        }

        running.value = true;
        failed.value = false;

        try {
            await setMeta('xsrf', xsrfToken());
            await sendOutbox();
            await pull();
            // Prune before fetching content: no downloads for entries beyond the limits.
            await prune(navigation.subscribedFeeds, await pendingEntryIds(), {
                unread: navigation.offlineLimits.unread_limit,
                saved: navigation.offlineLimits.saved_limit,
                readDays: navigation.offlineLimits.read_days,
            });
            await fetchContent();

            sessionExpired.value = false;
            lastSyncAt.value = new Date().toISOString();
            await setMeta('lastSyncAt', lastSyncAt.value);
            notifySynced();

            void prefetchImages();
            void requestPersistentStorage();
        } catch (error) {
            handleError(error);
        } finally {
            running.value = false;
            await refreshStatus();
        }
    }

    async function sendOutbox(): Promise<void> {
        // Pulling before a held change is sent would bring back the old counters.
        await holdsExpired();
        const result = await flushOutbox(sendMutations, () =>
            toast.error(trans('The server did not accept a change.')),
        );

        // Marked as read while the request was on its way: the local counters know more.
        if (result && !(await hasUnsentMarkRead())) {
            await navigation.applyCounts(result.counts);
        }
    }

    async function pull(): Promise<void> {
        let cursor = await usableCursor();
        let page: string | null = null;
        // A full sync replaces the store: whatever it does not send is gone.
        const seen = new Set<number>();
        let previousMark = (await getMeta('highWaterMark')) ?? 0;
        let incompleteBefore = await getMeta('incomplete');
        let addedInPull: number[] = [];

        for (;;) {
            const response = await fetchSync(cursor, page);
            // Marked as read meanwhile: decide between that and the pulled states only
            // when "Undo" is over, or it would restore an outdated state.
            await holdsExpired();
            // Together, so that an aborted pull leaves no rows nobody knows about.
            await db.transaction(
                'rw',
                db.entries,
                db.outbox,
                db.meta,
                async () => {
                    const added = await applyStates(response.states);
                    addedInPull.push(...added);

                    if (added.length > 0) {
                        await setMeta('incomplete', {
                            mark: incompleteBefore?.mark ?? previousMark,
                            ids: [
                                ...(incompleteBefore?.ids ?? []),
                                ...addedInPull,
                            ],
                        });
                    }
                },
            );
            addedInPull.forEach((id) => arrivals.set(id, previousMark));
            response.states.forEach((state) => seen.add(state.id));

            if (response.next_page !== null) {
                page = response.next_page;

                continue;
            }

            const bootstrap = response.bootstrap;

            if (!bootstrap) {
                return;
            }

            // Someone else signed in on this device: start over with their data.
            const knownUser = await getMeta('userId');
            if (knownUser !== undefined && knownUser !== bootstrap.user.id) {
                await clearLocalData();
                await setMeta('userId', bootstrap.user.id);
                arrivals.clear();
                seen.clear();
                previousMark = 0;
                incompleteBefore = undefined;
                addedInPull = [];
                cursor = null;
                page = null;

                continue;
            }

            const pending = await pendingEntryIds();
            const removed =
                cursor === null
                    ? (
                          (await db.entries
                              .toCollection()
                              .primaryKeys()) as number[]
                      ).filter((id) => !seen.has(id))
                    : (response.deleted ?? []);
            await db.entries.bulkDelete(
                removed.filter((id) => !pending.has(id)),
            );

            await setMeta('userId', bootstrap.user.id);
            await setMeta('cursor', response.cursor);
            // Nothing new was delivered: these are older entries that came back to the device.
            if (response.high_water_mark <= previousMark) {
                addedInPull.forEach((id) => arrivals.delete(id));

                if (incompleteBefore) {
                    await setMeta('incomplete', incompleteBefore);
                } else {
                    await db.meta.delete('incomplete');
                }
            }

            await setMeta('highWaterMark', response.high_water_mark);
            await navigation.applyBootstrap(
                (await hasUnsentMarkRead())
                    ? { ...bootstrap, counts: navigation.counts }
                    : bootstrap,
            );

            return;
        }
    }

    /**
     * The stored cursor, unless the last sync is so old that the server may
     * already have dropped the tombstones since then.
     */
    async function usableCursor(): Promise<string | null> {
        const cursor = (await getMeta('cursor')) ?? null;
        const last = await getMeta('lastSyncAt');
        const maxAgeMs =
            (navigation.offlineLimits.tombstone_days - 1) * 86400_000;

        return cursor !== null &&
            last !== undefined &&
            Date.now() - new Date(last).getTime() < maxAgeMs
            ? cursor
            : null;
    }

    async function fetchContent(): Promise<void> {
        const ids = await idsWithoutContent(navigation.feedContext);

        for (let i = 0; i < ids.length; i += CONTENT_BATCH_SIZE) {
            const chunk = ids.slice(i, i + CONTENT_BATCH_SIZE);
            const details = await fetchEntryBatch(chunk);
            await storeContent(details);

            // Not returned: no longer delivered to the user.
            const returned = new Set(details.map((d) => d.id));
            await db.entries.bulkDelete(
                chunk.filter((id) => !returned.has(id)),
            );

            // The newest are there: show them while the rest is still loading.
            if (i === 0 && ids.length > CONTENT_BATCH_SIZE) {
                notifySynced();
            }
        }

        await db.meta.delete('incomplete');
    }

    function imagePrefetchAllowed(): boolean {
        if (!isServiceWorkerActive()) {
            return false;
        }

        const connection = (
            navigator as Navigator & { connection?: NetworkInformation }
        ).connection;

        // Desktop browsers do not report the connection type.
        return (
            !ui.imagesOnWifiOnly ||
            connection?.type === undefined ||
            ['wifi', 'ethernet'].includes(connection.type)
        );
    }

    /**
     * Loads the images of stored articles once, so the service worker caches
     * them (CacheFirst on /img/*) for offline reading.
     */
    async function prefetchImages(): Promise<void> {
        if (prefetching || !imagePrefetchAllowed()) {
            return;
        }

        prefetching = true;

        try {
            const todo = prefetchOrder(
                await db.entries
                    .filter((e) => e.has_content && !e.images_cached)
                    .toArray(),
            );

            for (const entry of todo) {
                const estimate = await navigator.storage?.estimate();

                if (
                    !online.value ||
                    (estimate?.usage ?? 0) > IMAGE_BUDGET_BYTES
                ) {
                    break;
                }

                const urls = imageUrls(entry.content_html);
                if (entry.thumbnail_url) {
                    urls.push(entry.thumbnail_url);
                }

                const results = await Promise.allSettled(
                    urls.map((url) => fetch(url)),
                );
                const anyLoaded = results.some(
                    (r) => r.status === 'fulfilled' && r.value.ok,
                );

                // Nothing loaded (offline, server down): try again next time.
                if (anyLoaded || urls.length === 0) {
                    await db.entries.update(entry.id, { images_cached: true });
                }
            }
        } finally {
            prefetching = false;
            await refreshStatus();
        }
    }

    async function requestPersistentStorage(): Promise<void> {
        if (
            navigator.storage?.persist &&
            !(await navigator.storage.persisted())
        ) {
            await navigator.storage.persist();
        }
    }

    async function refreshStatus(): Promise<void> {
        pending.value = await pendingCount();
        storedEntries.value = await db.entries.count();

        if (navigator.storage?.estimate) {
            const estimate = await navigator.storage.estimate();
            storage.value = {
                usage: estimate.usage ?? 0,
                persisted: (await navigator.storage.persisted?.()) ?? false,
            };
        }
    }

    function handleError(error: unknown): void {
        if (error instanceof ApiError && [401, 419].includes(error.status)) {
            sessionExpired.value = true;
        } else {
            failed.value = true;
            console.warn('Sync failed', error);
        }
    }

    /** On sign-out or user change: nothing of the previous user stays. */
    async function clearLocalData(): Promise<void> {
        await db.transaction('rw', db.entries, db.outbox, db.meta, async () => {
            await db.entries.clear();
            await db.outbox.clear();
            await db.meta.clear();
        });
    }

    return {
        online,
        running,
        failed,
        sessionExpired,
        lastSyncAt,
        pending,
        storedEntries,
        storage,
        init,
        sync,
        refresh,
        arrivedSince,
        flushSoon,
        flushNow,
        onSynced,
        clearLocalData,
    };
});
