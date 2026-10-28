<script setup lang="ts">
import { onMounted } from 'vue';
import { Sheet, SheetContent, SheetTitle } from '@/components/ui/sheet';
import { Toaster } from '@/components/ui/sonner';
import ReaderDrawer from './components/ReaderDrawer.vue';
import { useNavigationStore } from './stores/navigation';
import { useUiStore } from './stores/ui';

const navigation = useNavigationStore();
const ui = useUiStore();

onMounted(() => {
    void navigation.load();
});
</script>

<template>
    <div class="flex h-dvh overflow-hidden bg-background text-foreground">
        <aside
            class="hidden w-72 shrink-0 border-r border-border bg-sidebar lg:flex"
        >
            <ReaderDrawer />
        </aside>

        <Sheet v-model:open="ui.drawerOpen">
            <SheetContent side="left" class="w-[85vw] max-w-80 gap-0 p-0">
                <SheetTitle class="sr-only">{{
                    $t('Navigation menu')
                }}</SheetTitle>
                <ReaderDrawer @navigate="ui.drawerOpen = false" />
            </SheetContent>
        </Sheet>

        <main class="flex min-w-0 flex-1">
            <RouterView />
        </main>

        <Toaster position="bottom-center" />
    </div>
</template>
