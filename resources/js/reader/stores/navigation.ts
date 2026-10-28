import { defineStore } from 'pinia';
import { computed, ref, toRaw } from 'vue';
import { fetchBootstrap } from '../api/client';
import type { Bootstrap, ListScope, Subscription } from '../api/types';
import type { FeedContext } from '../db/entries';
import { getMeta, setMeta } from '../db/schema';

/**
 * Folders, subscriptions and counters for the drawer. Persisted in the
 * offline store and refreshed by every sync.
 */
export const useNavigationStore = defineStore('navigation', () => {
    const bootstrap = ref<Bootstrap | null>(null);

    const loaded = computed(() => bootstrap.value !== null);
    const folders = computed(() => bootstrap.value?.folders ?? []);
    const subscriptions = computed(() => bootstrap.value?.subscriptions ?? []);
    const savedSearches = computed(() => bootstrap.value?.saved_searches ?? []);
    const counts = computed(
        () =>
            bootstrap.value?.counts ?? {
                unread: {},
                saved_searches: {},
                starred: 0,
                read_later: 0,
            },
    );
    const pushPublicKey = computed(
        () => bootstrap.value?.push?.public_key ?? null,
    );
    const offlineLimits = computed(
        () =>
            bootstrap.value?.offline ?? {
                unread_limit: 2000,
                saved_limit: 1000,
                read_days: 7,
            },
    );

    /** From the offline store; from the server only on the very first start. */
    async function load(): Promise<void> {
        const stored = await getMeta('bootstrap');

        if (stored) {
            bootstrap.value = stored;

            return;
        }

        await applyBootstrap(await fetchBootstrap());
    }

    async function applyBootstrap(fresh: Bootstrap): Promise<void> {
        bootstrap.value = fresh;
        await persist();
    }

    async function applyCounts(fresh: Bootstrap['counts']): Promise<void> {
        if (bootstrap.value) {
            bootstrap.value.counts = fresh;
            await persist();
        }
    }

    function persist(): Promise<void> {
        return bootstrap.value
            ? setMeta('bootstrap', structuredClone(toRaw(bootstrap.value)))
            : Promise.resolve();
    }

    const byTitle = (a: Subscription, b: Subscription) =>
        a.title.localeCompare(b.title, 'de', { sensitivity: 'base' });

    const subscriptionsByFolder = computed(() => {
        const map = new Map<number | null, Subscription[]>();

        for (const subscription of [...subscriptions.value].sort(byTitle)) {
            const list = map.get(subscription.folder_id) ?? [];
            list.push(subscription);
            map.set(subscription.folder_id, list);
        }

        return map;
    });

    const subscribedFeeds = computed(
        () => new Set(subscriptions.value.map((s) => s.feed_id)),
    );

    /** Which feeds a list covers, for queries against the offline store. */
    const feedContext = computed<FeedContext>(() => ({
        subscribedFeeds: subscribedFeeds.value,
        feedsOfFolder: (folderId) =>
            new Set(
                (subscriptionsByFolder.value.get(folderId) ?? []).map(
                    (s) => s.feed_id,
                ),
            ),
    }));

    function subscriptionForFeed(feedId: number): Subscription | undefined {
        return subscriptions.value.find((s) => s.feed_id === feedId);
    }

    function unreadForFeed(feedId: number): number {
        return counts.value.unread[feedId] ?? 0;
    }

    function unreadForFolder(folderId: number): number {
        return (subscriptionsByFolder.value.get(folderId) ?? []).reduce(
            (sum, s) => sum + unreadForFeed(s.feed_id),
            0,
        );
    }

    const totalUnread = computed(() =>
        subscriptions.value.reduce(
            (sum, s) => sum + unreadForFeed(s.feed_id),
            0,
        ),
    );

    /**
     * Local counter update for a change the server has not confirmed yet
     * (possibly offline); the next sync replaces it with the real numbers.
     */
    function adjust(
        counter: 'unread' | 'starred' | 'read_later',
        delta: number,
        feedId?: number,
    ): void {
        const current = bootstrap.value?.counts;

        if (!current) {
            return;
        }

        if (counter !== 'unread') {
            current[counter] = Math.max(0, current[counter] + delta);
        } else if (feedId !== undefined && subscribedFeeds.value.has(feedId)) {
            current.unread[feedId] = Math.max(0, unreadForFeed(feedId) + delta);
        }

        void persist();
    }

    function unreadForSavedSearch(savedSearchId: number): number {
        return counts.value.saved_searches?.[savedSearchId] ?? 0;
    }

    function savedSearchName(savedSearchId: number): string | undefined {
        return savedSearches.value.find((s) => s.id === savedSearchId)?.name;
    }

    /** Local update of saved search counters (see adjust()). */
    function adjustSavedSearches(ids: number[], delta: number): void {
        const current = bootstrap.value?.counts;

        if (!current || ids.length === 0) {
            return;
        }

        current.saved_searches ??= {};
        for (const id of ids) {
            current.saved_searches[id] = Math.max(
                0,
                unreadForSavedSearch(id) + delta,
            );
        }

        void persist();
    }

    /** After "mark all as read": no unread entries left in these feeds. */
    function clearUnread(feedIds: Iterable<number>): void {
        const current = bootstrap.value?.counts;

        if (!current) {
            return;
        }

        for (const feedId of feedIds) {
            delete current.unread[feedId];
        }

        void persist();
    }

    /** Feeds a list covers (subscribed ones only). */
    function feedsOfScope(scope: ListScope): number[] {
        if (scope.feed_id !== undefined) {
            return [scope.feed_id];
        }

        if (scope.folder_id !== undefined) {
            return [...feedContext.value.feedsOfFolder(scope.folder_id)];
        }

        return [...subscribedFeeds.value];
    }

    function folderName(folderId: number): string | undefined {
        return folders.value.find((f) => f.id === folderId)?.name;
    }

    function unreadForScope(scope: ListScope): number {
        if (scope.saved_search_id !== undefined) {
            return unreadForSavedSearch(scope.saved_search_id);
        }

        if (scope.feed_id !== undefined) {
            return unreadForFeed(scope.feed_id);
        }

        if (scope.folder_id !== undefined) {
            return unreadForFolder(scope.folder_id);
        }

        return totalUnread.value;
    }

    return {
        loaded,
        folders,
        savedSearches,
        subscriptions,
        counts,
        offlineLimits,
        pushPublicKey,
        load,
        applyBootstrap,
        applyCounts,
        subscriptionsByFolder,
        subscribedFeeds,
        feedContext,
        subscriptionForFeed,
        unreadForFeed,
        unreadForFolder,
        totalUnread,
        adjust,
        clearUnread,
        unreadForSavedSearch,
        savedSearchName,
        adjustSavedSearches,
        feedsOfScope,
        folderName,
        unreadForScope,
    };
});
