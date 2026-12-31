<script setup lang="ts">
import { computed } from 'vue';
import { useRoute } from 'vue-router';

/**
 * List on the left, article on the right (from lg). On phones the article
 * covers the list, so the list keeps its scroll position.
 */
defineProps<{ placeholder?: string }>();

const route = useRoute();
const entryOpen = computed(
    () =>
        route.params.entryId !== undefined ||
        route.params.digestId !== undefined ||
        route.params.movieId !== undefined,
);
</script>

<template>
    <div class="relative flex min-w-0 flex-1">
        <section
            class="flex min-w-0 flex-1 flex-col border-r border-border lg:w-[26rem] lg:flex-none"
        >
            <header
                class="reader-toolbar flex h-14 shrink-0 items-center gap-1 border-b border-border px-2"
            >
                <slot name="header" />
            </header>
            <slot />
        </section>

        <section
            v-if="entryOpen"
            class="safe-area fixed inset-0 z-20 flex min-w-0 flex-col bg-background lg:static lg:z-auto lg:flex-1"
        >
            <RouterView />
        </section>
        <section
            v-else
            class="hidden flex-1 items-center justify-center text-sm text-muted-foreground lg:flex"
        >
            {{ placeholder ?? $t('Select an article') }}
        </section>
    </div>
</template>
