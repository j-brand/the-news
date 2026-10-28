import { useLocalStorage } from '@vueuse/core';
import { defineStore } from 'pinia';
import { ref } from 'vue';

/**
 * Per-device view preferences (localStorage) and transient UI state.
 */
export const useUiStore = defineStore('ui', () => {
    const drawerOpen = ref(false);
    /** In feed and folder lists: show read entries too, not only unread ones. */
    const showRead = useLocalStorage('reader.showRead', false);
    const order = useLocalStorage<'newest' | 'oldest'>(
        'reader.order',
        'newest',
    );
    /** Prefetch article images for offline reading only on Wi-Fi. */
    const imagesOnWifiOnly = useLocalStorage('reader.imagesOnWifiOnly', true);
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
        showRead,
        order,
        imagesOnWifiOnly,
        collapsedFolders,
        toggleFolder,
    };
});
