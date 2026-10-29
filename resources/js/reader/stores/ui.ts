import { useLocalStorage } from '@vueuse/core';
import { defineStore } from 'pinia';
import { ref } from 'vue';
import type { ViewMode } from '../api/types';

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
    /** Default view of lists; a feed's own view (admin) overrides it. */
    const viewMode = useLocalStorage<ViewMode>('reader.viewMode', 'list');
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
        viewMode,
        density,
        imagesOnWifiOnly,
        reading,
        collapsedFolders,
        toggleFolder,
    };
});
