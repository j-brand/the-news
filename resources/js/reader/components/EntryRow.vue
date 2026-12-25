<script setup lang="ts">
import { Bookmark, CheckCheck, Star, Zap } from '@lucide/vue';
import { useSwipe } from '@vueuse/core';
import { computed, ref } from 'vue';
import { useRoute } from 'vue-router';
import type { Entry, ViewMode } from '../api/types';
import {
    queryTerms,
    SEARCH_TERM_COLOR,
    splitHighlights,
} from '../lib/highlight';
import { isCancelled, startsAtScreenEdge } from '../lib/swipe';
import { formatRelative } from '../lib/time';
import { listRouteName } from '../router';
import { useEntriesStore } from '../stores/entries';
import { useNavigationStore } from '../stores/navigation';
import { useUiStore } from '../stores/ui';

const props = defineProps<{ entry: Entry; mode: ViewMode }>();

/** Distance in px a row has to travel before a swipe triggers its action. */
const SWIPE_THRESHOLD = 80;

const route = useRoute();
const entries = useEntriesStore();
const navigation = useNavigationStore();
const ui = useUiStore();

const subscription = computed(() =>
    navigation.subscriptionForFeed(props.entry.feed_id),
);
/** Keywords from the settings, plus the search terms when listing search results. */
const titleParts = computed(() =>
    splitHighlights(props.entry.title ?? '', [
        ...navigation.highlightTerms,
        ...(typeof route.query.q === 'string'
            ? queryTerms(route.query.q).map((term) => ({
                  term,
                  color: SEARCH_TERM_COLOR,
              }))
            : []),
    ]),
);
/** Claude's one-line summary replaces the feed's teaser (also in list mode). */
const teaser = computed(() => props.entry.ai_summary || props.entry.summary);
/** Cards set to headline only: no teaser, a slightly larger title. */
const headlineOnly = computed(
    () => props.mode === 'cards' && ui.cardsHeadlineOnly,
);
const isActive = computed(
    () => Number(route.params.entryId) === props.entry.id,
);
const to = computed(() => ({
    name: `${listRouteName(route)}.entry`,
    params: { ...route.params, entryId: props.entry.id },
    query: route.query,
}));

const row = ref<HTMLElement | null>(null);
const offset = ref(0);
let swiped = false;
let ignoreSwipe = false;

// Swipe left toggles read, swipe right toggles starred.
const { isSwiping, lengthX, lengthY } = useSwipe(row, {
    threshold: 10,
    // A swipe produces no click on touch screens, so forget it on the next touch.
    onSwipeStart(event) {
        swiped = false;
        ignoreSwipe = startsAtScreenEdge(event);
    },
    onSwipe() {
        if (!ignoreSwipe && Math.abs(lengthX.value) > Math.abs(lengthY.value)) {
            offset.value = Math.max(-120, Math.min(120, -lengthX.value));
        }
    },
    onSwipeEnd(event) {
        if (isCancelled(event)) {
            offset.value = 0;

            return;
        }

        if (offset.value <= -SWIPE_THRESHOLD) {
            void entries.toggleWithUndo(props.entry, 'read');
        } else if (offset.value >= SWIPE_THRESHOLD) {
            void entries.toggleWithUndo(props.entry, 'starred');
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
    <div
        ref="row"
        class="relative overflow-hidden"
        :class="
            mode === 'cards'
                ? 'rounded-lg border border-border'
                : 'border-b border-border'
        "
    >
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
            class="relative block bg-background transition-colors select-none hover:bg-muted/60"
            :class="[
                {
                    'bg-accent shadow-[inset_3px_0_0_var(--primary)] hover:bg-accent':
                        isActive,
                    // Claude: not interesting for the user.
                    'opacity-60': entry.relevance === 0 && !isActive,
                },
                mode === 'cards' ? '' : 'px-4 py-(--row-py)',
            ]"
            :style="{
                transform: `translateX(${offset}px)`,
                transition: isSwiping ? 'none' : 'transform 0.2s ease-out',
            }"
            @click="onClick"
        >
            <img
                v-if="mode === 'cards' && entry.thumbnail_url"
                :src="entry.thumbnail_url"
                alt=""
                class="aspect-video w-full bg-muted object-cover"
                :class="{ 'opacity-60': entry.is_read }"
                loading="lazy"
            />
            <div
                :class="{
                    'px-4 py-(--row-py)': mode === 'cards',
                    'flex gap-3': mode === 'magazine',
                }"
            >
                <div class="min-w-0 flex-1">
                    <div
                        class="flex items-center gap-2 text-xs text-muted-foreground"
                    >
                        <!-- Unread shows as a bold title; screen readers get it as text. -->
                        <span v-if="!entry.is_read" class="sr-only">
                            {{ $t('Unread') }}
                        </span>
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
                        <Zap
                            v-if="entry.relevance === 3"
                            class="size-3.5 shrink-0 fill-current text-orange-500"
                            :aria-label="$t('Important')"
                        />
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
                        class="mt-(--row-gap) leading-snug tracking-[-0.005em]"
                        :class="[
                            headlineOnly
                                ? 'text-[calc(var(--row-title)+0.125rem)]'
                                : 'text-(length:--row-title)',
                            entry.is_read
                                ? 'text-muted-foreground'
                                : 'font-semibold text-foreground',
                            mode === 'cards' ? 'line-clamp-3' : 'line-clamp-2',
                        ]"
                    >
                        <template v-if="entry.title">
                            <template v-for="(part, i) in titleParts" :key="i">
                                <mark
                                    v-if="part.color"
                                    class="reader-highlight"
                                    :style="{ backgroundColor: part.color }"
                                    >{{ part.text }}</mark
                                ><template v-else>{{ part.text }}</template>
                            </template>
                        </template>
                        <template v-else>{{ $t('(no title)') }}</template>
                    </div>
                    <p
                        v-if="
                            teaser &&
                            !headlineOnly &&
                            (mode !== 'list' || entry.ai_summary)
                        "
                        class="mt-(--row-gap) text-sm leading-relaxed text-muted-foreground"
                        :class="
                            mode === 'cards'
                                ? 'line-clamp-3'
                                : mode === 'list'
                                  ? 'line-clamp-1'
                                  : 'line-clamp-2'
                        "
                    >
                        {{ teaser }}
                    </p>
                </div>
                <img
                    v-if="mode === 'magazine' && entry.thumbnail_url"
                    :src="entry.thumbnail_url"
                    alt=""
                    class="size-20 shrink-0 rounded-md bg-muted object-cover"
                    :class="{ 'opacity-60': entry.is_read }"
                    loading="lazy"
                />
            </div>
        </RouterLink>
    </div>
</template>
