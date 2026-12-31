import { useLocalStorage } from '@vueuse/core';
import { defineStore } from 'pinia';
import { ref } from 'vue';
import type { FeedDelivery, ViewMode } from '../api/types';

/** "Only important" keeps articles rated at least this (0–3) and unrated ones. */
export const IMPORTANT_RELEVANCE = 2;

export type Density = 'compact' | 'normal' | 'comfortable';

export type ReadingSettings = {
    size: 's' | 'm' | 'l' | 'xl';
    font: 'sans' | 'serif';
    width: 'narrow' | 'normal' | 'wide';
    theme: 'default' | 'sepia';
};

/**
 * Per-device view preferences (localStorage) and transient UI state.
 */
export const useUiStore = defineStore('ui', () => {
    const drawerOpen = ref(false);
    const shortcutsOpen = ref(false);
    /** "Add feed" dialog, optionally prefilled (e.g. from a shared link). */
    const addFeed = ref<{ open: boolean; input: string }>({
        open: false,
        input: '',
    });

    function openAddFeed(input = ''): void {
        drawerOpen.value = false;
        addFeed.value = { open: true, input };
    }
    /** In feed and folder lists: show read entries too, not only unread ones. */
    const showRead = useLocalStorage('reader.showRead', false);
    const order = useLocalStorage<'newest' | 'oldest'>(
        'reader.order',
        'newest',
    );
    /** In lists: hide articles Claude rated below IMPORTANT_RELEVANCE. */
    const importantOnly = useLocalStorage('reader.importantOnly', false);
    /** Releases: only films the user's cinema shows. */
    const cinemaOnly = useLocalStorage('reader.cinemaOnly', false);
    /** Default view of lists; a feed's own view (admin) overrides it. */
    const viewMode = useLocalStorage<ViewMode>('reader.viewMode', 'list');
    /** Cards show only the headline (a little larger), without teaser. */
    const cardsHeadlineOnly = useLocalStorage(
        'reader.cardsHeadlineOnly',
        false,
    );
    /** Articles count as read once they scroll out of the list at the top. */
    const markReadOnScroll = useLocalStorage('reader.markReadOnScroll', false);
    /** Spacing of lists and the drawer. */
    const density = useLocalStorage<Density>('reader.density', 'normal');
    /** Prefetch article images for offline reading only on Wi-Fi. */
    const imagesOnWifiOnly = useLocalStorage('reader.imagesOnWifiOnly', true);
    /** Article typography on this device. */
    const reading = useLocalStorage<ReadingSettings>(
        'reader.reading',
        { size: 'm', font: 'sans', width: 'normal', theme: 'default' },
        { mergeDefaults: true },
    );
    /** Briefings marked as done on this device (the newest few). */
    const dismissedDigests = useLocalStorage<number[]>(
        'reader.dismissedDigests',
        [],
    );

    function dismissDigest(id: number): void {
        dismissedDigests.value = [...dismissedDigests.value, id].slice(-50);
    }

    /**
     * Notices about feeds without new articles, hidden on this device. The key
     * holds the date, so a feed that recovers and stops again is pointed out anew.
     */
    const dismissedFeedProblems = useLocalStorage<string[]>(
        'reader.dismissedFeedProblems',
        [],
    );

    function feedProblemKey(feedId: number, problem: FeedDelivery): string {
        return `${feedId}:${problem.state}:${problem.since ?? ''}`;
    }

    function dismissFeedProblem(feedId: number, problem: FeedDelivery): void {
        dismissedFeedProblems.value = [
            ...dismissedFeedProblems.value,
            feedProblemKey(feedId, problem),
        ].slice(-100);
    }

    function isFeedProblemDismissed(
        feedId: number,
        problem: FeedDelivery,
    ): boolean {
        const key = feedProblemKey(feedId, problem);

        // The server forgets the date once the feed's last article is deleted.
        return dismissedFeedProblems.value.some((dismissed) =>
            problem.since === null
                ? dismissed.startsWith(key)
                : dismissed === key,
        );
    }

    const collapsedFolders = useLocalStorage<number[]>(
        'reader.collapsedFolders',
        [],
    );

    function toggleFolder(folderId: number): void {
        collapsedFolders.value = collapsedFolders.value.includes(folderId)
            ? collapsedFolders.value.filter((id) => id !== folderId)
            : [...collapsedFolders.value, folderId];
    }

    return {
        drawerOpen,
        shortcutsOpen,
        addFeed,
        openAddFeed,
        showRead,
        order,
        importantOnly,
        cinemaOnly,
        viewMode,
        cardsHeadlineOnly,
        markReadOnScroll,
        density,
        imagesOnWifiOnly,
        reading,
        collapsedFolders,
        toggleFolder,
        dismissedDigests,
        dismissDigest,
        dismissFeedProblem,
        isFeedProblemDismissed,
    };
});
