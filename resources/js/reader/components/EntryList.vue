<script setup lang="ts">
import { useIntersectionObserver } from '@vueuse/core';
import { nextTick, onBeforeUnmount, ref, watch, watchEffect } from 'vue';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import type { ViewMode } from '../api/types';
import { useEntriesStore } from '../stores/entries';
import { useSyncStore } from '../stores/sync';
import { useUiStore } from '../stores/ui';
import EntryRow from './EntryRow.vue';

defineProps<{ mode: ViewMode }>();

const entries = useEntriesStore();
const sync = useSyncStore();
const ui = useUiStore();

const container = ref<HTMLElement | null>(null);
const sentinel = ref<HTMLElement | null>(null);
const sentinelVisible = ref(false);

useIntersectionObserver(
    sentinel,
    ([observed]) => {
        sentinelVisible.value = observed?.isIntersecting ?? false;
    },
    { root: container, rootMargin: '0px 0px 800px 0px' },
);

/**
 * "Seen means read": an unread article that was in view and then left the
 * list at the top (scrolled past) is marked as read. Rows that were never in
 * view, e.g. above a restored scroll position, stay as they are.
 */
let rowObserver: IntersectionObserver | null = null;
const seen = new Set<number>();

function observeRows(): void {
    container.value
        ?.querySelectorAll<HTMLElement>('[data-entry-id]')
        .forEach((row) => rowObserver?.observe(row));
}

function onRowsChanged(observed: IntersectionObserverEntry[]): void {
    for (const {
        target,
        isIntersecting,
        boundingClientRect,
        rootBounds,
    } of observed) {
        const id = Number((target as HTMLElement).dataset.entryId);

        if (isIntersecting) {
            seen.add(id);
            continue;
        }

        // Gone from the list, or the list is hidden (article open on a phone): not scrolled past.
        if (!target.isConnected || boundingClientRect.height === 0) {
            if (!target.isConnected) {
                rowObserver?.unobserve(target);
                seen.delete(id);
            }

            continue;
        }

        if (
            seen.has(id) &&
            rootBounds !== null &&
            boundingClientRect.bottom <= rootBounds.top
        ) {
            seen.delete(id);
            const entry = entries.find(id);

            if (entry && !entry.is_read) {
                void entries.setFlag(entry, 'read', true);
            }
        }
    }
}

watch(
    () => ui.markReadOnScroll && container.value !== null,
    (active) => {
        rowObserver?.disconnect();
        rowObserver = null;
        seen.clear();

        if (active) {
            rowObserver = new IntersectionObserver(onRowsChanged, {
                root: container.value,
            });
            observeRows();
        }
    },
    { immediate: true },
);

// New pages and a new list: observe the rows that came in.
watch(
    () => entries.entries.length && entries.entries[0]?.id,
    () => {
        if (rowObserver !== null) {
            void nextTick(observeRows);
        }
    },
);

onBeforeUnmount(() => rowObserver?.disconnect());

// Keeps loading while the end of the list is in (or near) view, also when
// one page is not enough to fill the screen.
watchEffect(() => {
    if (
        sentinelVisible.value &&
        !entries.loading &&
        !entries.finished &&
        !entries.failed
    ) {
        void entries.loadMore();
    }
});
</script>

<template>
    <div ref="container" class="overflow-y-auto overscroll-contain">
        <div
            v-if="entries.hasNewer"
            class="sticky top-0 z-10 flex justify-center py-2"
        >
            <Button
                size="sm"
                class="rounded-full shadow"
                @click="entries.scope && entries.open(entries.scope, true)"
            >
                {{ $t('New articles') }}
            </Button>
        </div>

        <slot name="before" />

        <div :class="{ 'space-y-3 p-3': mode === 'cards' }">
            <EntryRow
                v-for="entry in entries.entries"
                :key="entry.id"
                :data-entry-id="entry.id"
                :entry="entry"
                :mode="mode"
            />
        </div>

        <template v-if="entries.loading && entries.entries.length === 0">
            <div
                v-for="i in 8"
                :key="i"
                class="space-y-2 border-b border-border px-4 py-3"
            >
                <Skeleton class="h-3 w-1/3" />
                <Skeleton class="h-4 w-full" />
            </div>
        </template>

        <p
            v-if="entries.finished && entries.entries.length === 0"
            class="px-4 py-12 text-center text-sm text-muted-foreground"
        >
            {{
                entries.scope?.view === 'unread'
                    ? $t('No unread articles')
                    : $t('No articles')
            }}
        </p>

        <div
            v-if="entries.failed"
            class="flex flex-col items-center gap-3 px-4 py-8 text-sm text-muted-foreground"
        >
            {{ $t('Could not load articles.') }}
            <Button variant="outline" size="sm" @click="entries.loadMore()">
                {{ $t('Retry') }}
            </Button>
        </div>

        <p
            v-if="
                entries.finished && entries.entries.length > 0 && !sync.online
            "
            class="px-4 py-6 text-center text-xs text-muted-foreground"
        >
            {{ $t('Older articles are only available online.') }}
        </p>

        <div ref="sentinel" class="h-px" />
    </div>
</template>
