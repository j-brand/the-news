import { defineStore } from 'pinia';
import { computed, ref } from 'vue';
import { fetchBootstrap } from '../api/client';
import type { Counts, Folder, ListScope, Subscription } from '../api/types';

/**
 * Folders, subscriptions and counters for the drawer, loaded from `bootstrap`.
 */
export const useNavigationStore = defineStore('navigation', () => {
    const loaded = ref(false);
    const folders = ref<Folder[]>([]);
    const subscriptions = ref<Subscription[]>([]);
    const counts = ref<Counts>({ unread: {}, starred: 0, read_later: 0 });

    async function load(): Promise<void> {
        const data = await fetchBootstrap();
        folders.value = data.folders;
        subscriptions.value = data.subscriptions;
        counts.value = data.counts;
        loaded.value = true;
    }

    function applyCounts(fresh: Counts): void {
        counts.value = fresh;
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

    /** Optimistic counter update before the server confirms. */
    function adjust(
        counter: 'unread' | 'starred' | 'read_later',
        delta: number,
        feedId?: number,
    ): void {
        if (counter !== 'unread') {
            counts.value[counter] = Math.max(0, counts.value[counter] + delta);

            return;
        }

        if (feedId !== undefined && subscriptionForFeed(feedId)) {
            counts.value.unread[feedId] = Math.max(
                0,
                unreadForFeed(feedId) + delta,
            );
        }
    }

    function folderName(folderId: number): string | undefined {
        return folders.value.find((f) => f.id === folderId)?.name;
    }

    function unreadForScope(scope: ListScope): number {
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
        subscriptions,
        counts,
        load,
        applyCounts,
        subscriptionsByFolder,
        subscriptionForFeed,
        unreadForFeed,
        unreadForFolder,
        totalUnread,
        adjust,
        folderName,
        unreadForScope,
    };
});
