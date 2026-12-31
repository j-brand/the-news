<script setup lang="ts">
import { onMounted, ref, watchEffect } from 'vue';
import { Sheet, SheetContent, SheetTitle } from '@/components/ui/sheet';
import { Toaster } from '@/components/ui/sonner';
import { login } from '@/routes';
import AddFeedDialog from './components/AddFeedDialog.vue';
import AudioPlayer from './components/AudioPlayer.vue';
import ReaderDrawer from './components/ReaderDrawer.vue';
import ShortcutsDialog from './components/ShortcutsDialog.vue';
import { useReaderShortcuts } from './lib/shortcuts';
import { useCinemaStore } from './stores/cinema';
import { useEntriesStore } from './stores/entries';
import { useNavigationStore } from './stores/navigation';
import { useSyncStore } from './stores/sync';
import { useUiStore } from './stores/ui';

const navigation = useNavigationStore();
const entries = useEntriesStore();
const cinema = useCinemaStore();
const sync = useSyncStore();
const ui = useUiStore();
/** Lists need the subscriptions to filter, so they wait for them. */
const ready = ref(false);

useReaderShortcuts();

// On <html>, so the drawer sheet (teleported to <body>) picks it up too.
watchEffect(() => {
    document.documentElement.dataset.density = ui.density;
});

onMounted(async () => {
    sync.onSynced(() => void entries.refreshAfterSync());
    sync.onSynced(() => void cinema.refresh());
    await navigation.load().catch(() => {});
    await cinema.load().catch(() => {});
    ready.value = true;
    await sync.init();
});
</script>

<template>
    <div
        class="safe-area flex h-dvh flex-col overflow-hidden bg-background text-foreground"
    >
        <div
            v-if="sync.sessionExpired"
            class="flex shrink-0 items-center justify-center gap-2 bg-amber-500 px-4 py-2 text-sm text-black"
            role="alert"
        >
            {{ $t('Your session has expired. Unsent changes are kept.') }}
            <a :href="login.url()" class="font-semibold underline">
                {{ $t('Log in') }}
            </a>
        </div>

        <div class="flex min-h-0 flex-1">
            <aside
                class="hidden w-72 shrink-0 border-r border-border bg-sidebar lg:flex"
            >
                <ReaderDrawer />
            </aside>

            <Sheet v-model:open="ui.drawerOpen">
                <SheetContent
                    side="left"
                    class="safe-area w-[85vw] max-w-88 gap-0 p-0"
                >
                    <SheetTitle class="sr-only">{{
                        $t('Navigation menu')
                    }}</SheetTitle>
                    <ReaderDrawer @navigate="ui.drawerOpen = false" />
                </SheetContent>
            </Sheet>

            <main class="flex min-w-0 flex-1">
                <RouterView v-if="ready" />
            </main>
        </div>

        <!-- Outside the views, so playback goes on while browsing. -->
        <AudioPlayer />

        <ShortcutsDialog />
        <AddFeedDialog />
        <Toaster position="bottom-center" />
    </div>
</template>
