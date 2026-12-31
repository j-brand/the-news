import { defineStore } from 'pinia';
import { computed, ref } from 'vue';
import { fetchBootstrap } from '../api/client';
import type {
    Bootstrap,
    Digest,
    FeedDelivery,
    ListScope,
    Subscription,
} from '../api/types';
import type { FeedContext } from '../db/entries';
import type { HighlightTerm } from '../lib/highlight';
import { getMeta, setMeta } from '../db/schema';
import { useUiStore } from './ui';

/**
 * Folders, subscriptions and counters for the drawer. Persisted in the
 * offline store and refreshed by every sync.
 */
export const useNavigationStore = defineStore('navigation', () => {
    const bootstrap = ref<Bootstrap | null>(null);
    const ui = useUiStore();

    const loaded = computed(() => bootstrap.value !== null);
    const folders = computed(() => bootstrap.value?.folders ?? []);
    const subscriptions = computed(() => bootstrap.value?.subscriptions ?? []);
    const savedSearches = computed(() => bootstrap.value?.saved_searches ?? []);
    const tags = computed(() => bootstrap.value?.tags ?? []);
    const digests = computed(() => bootstrap.value?.digests ?? []);
    const counts = computed(
        () =>
            bootstrap.value?.counts ?? {
                unread: {},
                saved_searches: {},
                starred: 0,
                read_later: 0,
            },
    );
    /** Keywords to highlight (settings), with their colours. */
    const highlightTerms = computed<HighlightTerm[]>(() => {
        const raw = bootstrap.value?.user.settings.highlights;

        return Array.isArray(raw)
            ? raw.filter(
                  (item): item is HighlightTerm =>
                      typeof item?.term === 'string' &&
                      typeof item?.color === 'string',
              )
            : [];
    });
    /** Name and state of the cinema section; null when there is none. */
    const cinema = computed(() => bootstrap.value?.cinema ?? null);
    const pushPublicKey = computed(
        () => bootstrap.value?.push?.public_key ?? null,
    );
    const offlineLimits = computed(
        () =>
            bootstrap.value?.offline ?? {
                unread_limit: 2000,
                saved_limit: 1000,
                read_days: 7,
                tombstone_days: 30,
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

    /** A plain copy: nested reactive proxies (e.g. new tags) cannot be stored. */
    function persist(): Promise<void> {
        return bootstrap.value
            ? setMeta(
                  'bootstrap',
                  JSON.parse(JSON.stringify(bootstrap.value)) as Bootstrap,
              )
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

    /** Feeds of the folders in "my feed" (Claude rates them). */
    const myFeedFeeds = computed(() => {
        const folderIds = new Set(
            folders.value.filter((f) => f.in_my_feed).map((f) => f.id),
        );

        return new Set(
            subscriptions.value
                .filter(
                    (s) => s.folder_id !== null && folderIds.has(s.folder_id),
                )
                .map((s) => s.feed_id),
        );
    });

    /** Whether any folder feeds "my feed"; otherwise it stays empty. */
    const hasMyFeed = computed(() => folders.value.some((f) => f.in_my_feed));

    /** Which feeds a list covers, for queries against the offline store. */
    const feedContext = computed<FeedContext>(() => ({
        subscribedFeeds: subscribedFeeds.value,
        feedsOfFolder: (folderId) =>
            new Set(
                (subscriptionsByFolder.value.get(folderId) ?? []).map(
                    (s) => s.feed_id,
                ),
            ),
        myFeedFeeds: myFeedFeeds.value,
    }));

    function subscriptionForFeed(feedId: number): Subscription | undefined {
        return subscriptions.value.find((s) => s.feed_id === feedId);
    }

    /** Set when a feed no longer brings articles, unless the notice was hidden. */
    function deliveryProblem(subscription: Subscription): FeedDelivery | null {
        const delivery = subscription.delivery;

        return delivery &&
            delivery.state !== 'ok' &&
            !ui.isFeedProblemDismissed(subscription.feed_id, delivery)
            ? delivery
            : null;
    }

    /** Hours after which unread articles expire by default (settings); null: never. */
    const defaultExpiry = computed(() => {
        const hours = Number(bootstrap.value?.user.settings.expire_hours ?? 0);

        return hours > 0 ? hours : null;
    });

    function unreadForFeed(feedId: number): number {
        return counts.value.unread[feedId] ?? 0;
    }

    function unreadForFolder(folderId: number): number {
        return (subscriptionsByFolder.value.get(folderId) ?? []).reduce(
            (sum, s) => sum + unreadForFeed(s.feed_id),
            0,
        );
    }

    /** Folders that show a dot instead of a count (and stay out of the total). */
    const dotFolders = computed(
        () =>
            new Set(
                folders.value
                    .filter((f) => f.unread_indicator === 'dot')
                    .map((f) => f.id),
            ),
    );

    function folderUsesDot(folderId: number | null): boolean {
        return folderId !== null && dotFolders.value.has(folderId);
    }

    /** Whether a list shows a dot instead of its unread count. */
    function showsDot(scope: ListScope): boolean {
        if (scope.folder_id !== undefined) {
            return folderUsesDot(scope.folder_id);
        }

        if (scope.feed_id !== undefined) {
            return folderUsesDot(
                subscriptionForFeed(scope.feed_id)?.folder_id ?? null,
            );
        }

        return false;
    }

    const unreadInMyFeed = computed(() => counts.value.my_feed ?? 0);

    /** Unread articles of all feeds outside dot folders. */
    const totalUnread = computed(() =>
        subscriptions.value.reduce(
            (sum, s) =>
                folderUsesDot(s.folder_id)
                    ? sum
                    : sum + unreadForFeed(s.feed_id),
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

    /** Local update of the "my feed" counter (see adjust()). */
    function adjustMyFeed(delta: number): void {
        const current = bootstrap.value?.counts;

        if (current && delta !== 0) {
            current.my_feed = Math.max(0, (current.my_feed ?? 0) + delta);
            void persist();
        }
    }

    function tagName(tagId: number): string | undefined {
        return tags.value.find((t) => t.id === tagId)?.name;
    }

    function countForTag(tagId: number): number {
        return counts.value.tags?.[tagId] ?? 0;
    }

    /**
     * The tag with this name, created locally (negative id) when unknown;
     * the next sync replaces it with the server's.
     */
    function ensureTag(name: string): number {
        const existing = tags.value.find(
            (t) =>
                t.name.toLocaleLowerCase('de') === name.toLocaleLowerCase('de'),
        );

        if (existing || !bootstrap.value) {
            return existing?.id ?? 0;
        }

        const id = -Date.now();
        bootstrap.value.tags = [...tags.value, { id, name, color: null }];
        void persist();

        return id;
    }

    function adjustTagCount(tagId: number, delta: number): void {
        const current = bootstrap.value?.counts;

        if (current) {
            current.tags ??= {};
            current.tags[tagId] = Math.max(0, countForTag(tagId) + delta);
            void persist();
        }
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

    /** Takes a local counter change back: adds what got lost between two snapshots. */
    function restoreCounts(
        before: Bootstrap['counts'],
        after: Bootstrap['counts'],
    ): void {
        const current = bootstrap.value?.counts;

        if (!current) {
            return;
        }

        const restore = (
            into: Record<number, number>,
            from: Record<number, number>,
            to: Record<number, number>,
        ) => {
            for (const id of Object.keys(from).map(Number)) {
                into[id] = (into[id] ?? 0) + from[id] - (to[id] ?? 0);
            }
        };

        restore(current.unread, before.unread, after.unread);
        current.saved_searches ??= {};
        restore(
            current.saved_searches,
            before.saved_searches ?? {},
            after.saved_searches ?? {},
        );
        current.my_feed =
            (current.my_feed ?? 0) +
            (before.my_feed ?? 0) -
            (after.my_feed ?? 0);

        void persist();
    }

    /** Feeds a list covers (subscribed ones only). */
    function feedsOfScope(scope: ListScope): number[] {
        if (scope.my_feed) {
            return [...myFeedFeeds.value];
        }

        if (scope.feed_id !== undefined) {
            return [scope.feed_id];
        }

        if (scope.folder_id !== undefined) {
            return [...feedContext.value.feedsOfFolder(scope.folder_id)];
        }

        return [...subscribedFeeds.value];
    }

    /** The newest briefing of a folder, or of "my feed" (null). */
    function digestForFolder(folderId: number | null): Digest | undefined {
        return digests.value.find((d) => d.folder_id === folderId);
    }

    function folderName(folderId: number): string | undefined {
        return folders.value.find((f) => f.id === folderId)?.name;
    }

    function unreadForScope(scope: ListScope): number {
        if (scope.my_feed) {
            return unreadInMyFeed.value;
        }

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
        tags,
        subscriptions,
        counts,
        offlineLimits,
        cinema,
        pushPublicKey,
        highlightTerms,
        load,
        applyBootstrap,
        applyCounts,
        subscriptionsByFolder,
        subscribedFeeds,
        digests,
        hasMyFeed,
        unreadInMyFeed,
        adjustMyFeed,
        feedContext,
        subscriptionForFeed,
        deliveryProblem,
        defaultExpiry,
        unreadForFeed,
        unreadForFolder,
        totalUnread,
        folderUsesDot,
        showsDot,
        adjust,
        clearUnread,
        restoreCounts,
        tagName,
        countForTag,
        ensureTag,
        adjustTagCount,
        unreadForSavedSearch,
        savedSearchName,
        adjustSavedSearches,
        feedsOfScope,
        folderName,
        digestForFolder,
        unreadForScope,
    };
});
