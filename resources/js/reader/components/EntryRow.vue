<script setup lang="ts">
import { Bookmark, CheckCheck, Star } from '@lucide/vue';
import { useSwipe } from '@vueuse/core';
import { computed, ref } from 'vue';
import { useRoute } from 'vue-router';
import type { Entry } from '../api/types';
import { formatRelative } from '../lib/time';
import { listRouteName } from '../router';
import { useEntriesStore } from '../stores/entries';
import { useNavigationStore } from '../stores/navigation';

const props = defineProps<{ entry: Entry }>();

/** Distance in px a row has to travel before a swipe triggers its action. */
const SWIPE_THRESHOLD = 80;

const route = useRoute();
const entries = useEntriesStore();
const navigation = useNavigationStore();

const subscription = computed(() =>
    navigation.subscriptionForFeed(props.entry.feed_id),
);
const isActive = computed(
    () => Number(route.params.entryId) === props.entry.id,
);
const to = computed(() => ({
    name: `${listRouteName(route)}.entry`,
    params: { ...route.params, entryId: props.entry.id },
}));

const row = ref<HTMLElement | null>(null);
const offset = ref(0);
let swiped = false;

// Swipe left toggles read, swipe right toggles starred.
const { isSwiping, lengthX, lengthY } = useSwipe(row, {
    threshold: 10,
    onSwipe() {
        if (Math.abs(lengthX.value) > Math.abs(lengthY.value)) {
            offset.value = Math.max(-120, Math.min(120, -lengthX.value));
        }
    },
    onSwipeEnd() {
        if (offset.value <= -SWIPE_THRESHOLD) {
            void entries.toggle(props.entry, 'read');
        } else if (offset.value >= SWIPE_THRESHOLD) {
            void entries.toggle(props.entry, 'starred');
        }

        swiped = offset.value !== 0;
        offset.value = 0;
    },
});

function onClick(event: MouseEvent): void {
    if (swiped) {
        event.preventDefault();
        swiped = false;
    }
}
</script>

<template>
    <div ref="row" class="relative overflow-hidden border-b border-border">
        <div
            class="absolute inset-0 flex items-center justify-between px-5 text-white"
            :class="{
                'bg-amber-500': offset > 0,
                'bg-emerald-600': offset < 0,
            }"
            aria-hidden="true"
        >
            <Star v-if="offset > 0" class="size-5" />
            <span v-else />
            <CheckCheck v-if="offset < 0" class="size-5" />
        </div>
        <RouterLink
            :to="to"
            class="relative block bg-background px-4 py-3 select-none"
            :class="{ 'bg-accent': isActive }"
            :style="{
                transform: `translateX(${offset}px)`,
                transition: isSwiping ? 'none' : 'transform 0.2s ease-out',
            }"
            @click="onClick"
        >
            <div class="flex items-center gap-2 text-xs text-muted-foreground">
                <img
                    v-if="subscription?.icon_url"
                    :src="subscription.icon_url"
                    alt=""
                    class="size-3.5 shrink-0 rounded-sm"
                    loading="lazy"
                />
                <span class="min-w-0 truncate">
                    {{ subscription?.title ?? entry.feed_title }}
                </span>
                <span class="ml-auto shrink-0 tabular-nums">
                    {{ formatRelative(entry.published_at) }}
                </span>
                <Bookmark
                    v-if="entry.is_read_later"
                    class="size-3.5 shrink-0 fill-current text-sky-600"
                />
                <Star
                    v-if="entry.is_starred"
                    class="size-3.5 shrink-0 fill-current text-amber-500"
                />
            </div>
            <div
                class="mt-1 line-clamp-2 text-[15px] leading-snug"
                :class="
                    entry.is_read
                        ? 'text-muted-foreground'
                        : 'font-semibold text-foreground'
                "
            >
                {{ entry.title ?? $t('(no title)') }}
            </div>
        </RouterLink>
    </div>
</template>
