<script setup lang="ts">
import {
    ArrowLeft,
    Bookmark,
    ChevronDown,
    ChevronUp,
    Circle,
    CircleCheck,
    ExternalLink,
    FileText,
    Headphones,
    LoaderCircle,
    Pause,
    Play,
    Share2,
    Star,
} from '@lucide/vue';
import { useSwipe } from '@vueuse/core';
import { trans } from 'laravel-vue-i18n';
import { computed, nextTick, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { toast } from 'vue-sonner';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import { fetchDuplicates, fetchEntry, fetchFullText } from '../api/client';
import type { DuplicateLink, Entry, EntryDetail } from '../api/types';
import EntryFeedback from '../components/EntryFeedback.vue';
import ReadingSettings from '../components/ReadingSettings.vue';
import TagEditor from '../components/TagEditor.vue';
import { db } from '../db/schema';
import { displayHtml, readingMinutes } from '../lib/content';
import { highlightHtml, queryTerms, SEARCH_TERM_COLOR } from '../lib/highlight';
import { formatDuration } from '../lib/player';
import { isCancelled, startsAtScreenEdge } from '../lib/swipe';
import { formatLong } from '../lib/time';
import { listRouteName } from '../router';
import { useEntriesStore } from '../stores/entries';
import { useNavigationStore } from '../stores/navigation';
import { usePlayerStore } from '../stores/player';
import { useSyncStore } from '../stores/sync';
import { useUiStore } from '../stores/ui';

const route = useRoute();
const router = useRouter();
const entries = useEntriesStore();
const navigation = useNavigationStore();
const sync = useSyncStore();
const ui = useUiStore();
const player = usePlayerStore();

const entryId = computed(() => Number(route.params.entryId));
const detail = ref<EntryDetail | null>(null);
const loading = ref(false);
const failed = ref(false);
const scroller = ref<HTMLElement | null>(null);

/** The list row when the entry is in the open list, so both share one state. */
const entry = computed<Entry | null>(
    () => entries.find(entryId.value) ?? detail.value,
);
const feedTitle = computed(() =>
    entry.value
        ? (navigation.subscriptionForFeed(entry.value.feed_id)?.title ??
          entry.value.feed_title)
        : '',
);
const index = computed(() =>
    entries.entries.findIndex((e) => e.id === entryId.value),
);
const canShare = typeof navigator.share === 'function';
const loadingFullText = ref(false);
const canLoadFullText = computed(
    () =>
        sync.online &&
        !!detail.value &&
        !detail.value.has_full_text &&
        !!entry.value?.url,
);

/** Replaces the feed content with the full article (also in the offline store). */
async function loadFullText(): Promise<void> {
    const id = entryId.value;
    loadingFullText.value = true;

    try {
        const full = await fetchFullText(id);

        if (id === entryId.value && detail.value) {
            detail.value = {
                ...detail.value,
                content_html: full.content_html,
                has_full_text: true,
            };
        }

        await db.entries.update(id, {
            content_html: full.content_html,
            has_full_text: true,
            content_rev: full.content_rev,
            images_cached: false,
        });
    } catch {
        toast.error(trans('The full text could not be loaded.'));
    } finally {
        loadingFullText.value = false;
    }
}

/** Podcast episode of the entry; plays in the bar at the bottom. */
const audio = computed(() => detail.value?.audio ?? null);
const isCurrentEpisode = computed(
    () => player.episode?.entry_id === entryId.value,
);
const resumeAt = computed(() => player.resumeAt(entryId.value));
const audioSize = computed(() =>
    audio.value?.length
        ? `${Math.round(audio.value.length / 1_000_000)} MB`
        : null,
);

function playEpisode(): void {
    if (!audio.value || !entry.value) {
        return;
    }

    if (isCurrentEpisode.value) {
        player.toggle();

        return;
    }

    void player.play({
        entry_id: entry.value.id,
        feed_id: entry.value.feed_id,
        title: entry.value.title ?? trans('(no title)'),
        feed_title: feedTitle.value,
        url: audio.value.url,
        artwork:
            navigation.subscriptionForFeed(entry.value.feed_id)?.icon_url ??
            entry.value.thumbnail_url,
    });
}

const minutes = computed(() =>
    readingMinutes(detail.value?.content_html ?? null),
);
/** Keywords from the settings, plus the search terms when opened from a search. */
const highlightTerms = computed(() => [
    ...navigation.highlightTerms,
    ...(typeof route.query.q === 'string'
        ? queryTerms(route.query.q).map((term) => ({
              term,
              color: SEARCH_TERM_COLOR,
          }))
        : []),
]);
const contentHtml = computed(() =>
    detail.value?.content_html
        ? highlightHtml(
              displayHtml(detail.value.content_html),
              highlightTerms.value,
          )
        : null,
);

/** Other articles with the same news, set aside as duplicates. */
const alsoAt = ref<DuplicateLink[]>([]);

async function loadAlsoAt(id: number): Promise<void> {
    alsoAt.value = [];

    if (!sync.online) {
        return;
    }

    try {
        const links = await fetchDuplicates(id);

        if (id === entryId.value) {
            alsoAt.value = links;
        }
    } catch {
        // Only a hint: without it the article reads just as well.
    }
}

watch(
    entryId,
    async (id) => {
        void loadAlsoAt(id);
        detail.value = null;
        failed.value = false;
        loading.value = true;
        await nextTick();
        scroller.value?.scrollTo({ top: 0 });

        const listed = entries.find(id);
        if (listed && !listed.is_read) {
            void entries.setFlag(listed, 'read', true);
        }

        try {
            // Offline store first; the server only for entries not kept offline.
            const stored = await db.entries.get(id);
            const readable = stored?.has_content ? stored : null;
            const fetched =
                readable && !(readable.stale && sync.online)
                    ? readable
                    : await fetchEntry(id).catch((error: unknown) => {
                          // An older version is better than none.
                          if (readable) {
                              return readable;
                          }

                          throw error;
                      });

            if (id !== entryId.value) {
                return;
            }

            detail.value = fetched;

            // Through the reactive ref, so the header shows the new state.
            if (!listed && detail.value && !detail.value.is_read) {
                void entries.setFlag(detail.value, 'read', true);
            }
        } catch {
            if (id === entryId.value) {
                failed.value = true;
            }
        } finally {
            if (id === entryId.value) {
                loading.value = false;
            }
        }
    },
    { immediate: true },
);

/** Next/previous entry of the open list; replaces history so "back" returns to the list. */
async function go(step: 1 | -1): Promise<void> {
    const target = index.value + step;

    if (target < 0 || index.value === -1) {
        return;
    }

    if (target >= entries.entries.length && !entries.finished) {
        await entries.loadMore();
    }

    const next = entries.entries[target];

    if (next) {
        await router.replace({
            name: route.name ?? undefined,
            params: { ...route.params, entryId: next.id },
            query: route.query,
        });
    }
}

function close(): void {
    if (window.history.state?.back) {
        router.back();

        return;
    }

    const { entryId: _entryId, ...params } = route.params;
    void router.replace({
        name: listRouteName(route),
        params,
        query: route.query,
    });
}

function share(): void {
    if (entry.value?.url) {
        void navigator
            .share({ title: entry.value.title ?? '', url: entry.value.url })
            .catch(() => {});
    }
}

/** Code blocks and wide tables scroll sideways; swiping there must not change the article. */
function startsInScrollableArea(target: EventTarget | null): boolean {
    for (
        let node = target instanceof Element ? target : null;
        node && node !== scroller.value;
        node = node.parentElement
    ) {
        if (node.scrollWidth > node.clientWidth + 1) {
            return true;
        }
    }

    return false;
}

let ignoreSwipe = false;

// Swipe left/right on the article for the next/previous one.
const { lengthX, lengthY } = useSwipe(scroller, {
    threshold: 30,
    onSwipeStart(event) {
        ignoreSwipe =
            startsAtScreenEdge(event) || startsInScrollableArea(event.target);
    },
    onSwipeEnd(event, direction) {
        const horizontal =
            !ignoreSwipe &&
            !isCancelled(event) &&
            Math.abs(lengthX.value) > 100 &&
            Math.abs(lengthX.value) > 2 * Math.abs(lengthY.value);

        if (horizontal && direction === 'left') {
            void go(1);
        } else if (horizontal && direction === 'right') {
            void go(-1);
        }
    },
});
</script>

<template>
    <div class="flex h-full min-h-0 flex-col">
        <header
            class="reader-toolbar flex h-14 shrink-0 items-center gap-1 border-b border-border px-2"
        >
            <Button
                variant="ghost"
                size="icon"
                class="lg:hidden"
                :aria-label="$t('Back')"
                @click="close"
            >
                <ArrowLeft />
            </Button>
            <Button
                variant="ghost"
                size="icon"
                class="hidden lg:inline-flex"
                :aria-label="$t('Previous article')"
                :disabled="index <= 0"
                @click="go(-1)"
            >
                <ChevronUp />
            </Button>
            <Button
                variant="ghost"
                size="icon"
                class="hidden lg:inline-flex"
                :aria-label="$t('Next article')"
                :disabled="
                    index === -1 ||
                    (index >= entries.entries.length - 1 && entries.finished)
                "
                @click="go(1)"
            >
                <ChevronDown />
            </Button>

            <div class="flex-1" />

            <ReadingSettings />

            <template v-if="entry">
                <Button
                    variant="ghost"
                    size="icon"
                    :aria-label="
                        entry.is_read
                            ? $t('Mark as unread')
                            : $t('Mark as read')
                    "
                    @click="entries.toggle(entry, 'read')"
                >
                    <CircleCheck v-if="entry.is_read" />
                    <Circle v-else />
                </Button>
                <Button
                    variant="ghost"
                    size="icon"
                    :aria-label="$t('Star')"
                    :aria-pressed="entry.is_starred"
                    @click="entries.toggle(entry, 'starred')"
                >
                    <Star
                        :class="{
                            'fill-current text-amber-500': entry.is_starred,
                        }"
                    />
                </Button>
                <Button
                    variant="ghost"
                    size="icon"
                    :aria-label="$t('Read later')"
                    :aria-pressed="entry.is_read_later"
                    @click="entries.toggle(entry, 'read_later')"
                >
                    <Bookmark
                        :class="{
                            'fill-current text-sky-600': entry.is_read_later,
                        }"
                    />
                </Button>
                <Button
                    v-if="canShare && entry.url"
                    variant="ghost"
                    size="icon"
                    :aria-label="$t('Share')"
                    @click="share"
                >
                    <Share2 />
                </Button>
                <Button
                    v-if="entry.url"
                    variant="ghost"
                    size="icon"
                    as="a"
                    :href="entry.url"
                    target="_blank"
                    rel="noopener noreferrer"
                    :aria-label="$t('Open original')"
                >
                    <ExternalLink />
                </Button>
            </template>
        </header>

        <div
            ref="scroller"
            class="reader-article min-h-0 flex-1 overflow-y-auto"
            :data-size="ui.reading.size"
            :data-font="ui.reading.font"
            :data-width="ui.reading.width"
            :data-theme="ui.reading.theme"
        >
            <article
                v-if="entry"
                class="reader-measure mx-auto px-4 py-6 lg:px-8"
            >
                <div class="text-sm text-muted-foreground">{{ feedTitle }}</div>
                <h1 class="mt-1 text-2xl leading-tight font-bold text-balance">
                    <a
                        v-if="entry.url"
                        :href="entry.url"
                        target="_blank"
                        rel="noopener noreferrer"
                    >
                        {{ entry.title ?? $t('(no title)') }}
                    </a>
                    <template v-else>
                        {{ entry.title ?? $t('(no title)') }}
                    </template>
                </h1>
                <p class="mt-2 text-sm text-muted-foreground">
                    <template v-if="entry.author"
                        >{{ entry.author }} ·
                    </template>
                    <time :datetime="entry.published_at">
                        {{ formatLong(entry.published_at) }}
                    </time>
                    <template v-if="detail?.content_html">
                        ·
                        {{
                            $tChoice(
                                ':count min read|:count min read',
                                minutes,
                                {
                                    count: String(minutes),
                                },
                            )
                        }}
                    </template>
                </p>
                <p
                    v-if="alsoAt.length > 0"
                    class="mt-1 text-sm text-muted-foreground"
                >
                    {{ $t('Also at:') }}
                    <template v-for="(link, i) in alsoAt" :key="link.entry_id">
                        <a
                            v-if="link.url"
                            :href="link.url"
                            :title="link.title ?? undefined"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="underline underline-offset-2 hover:text-foreground"
                            >{{
                                navigation.subscriptionForFeed(link.feed_id)
                                    ?.title ?? link.feed_title
                            }}</a
                        ><template v-else>{{
                            navigation.subscriptionForFeed(link.feed_id)
                                ?.title ?? link.feed_title
                        }}</template
                        ><template v-if="i < alsoAt.length - 1">, </template>
                    </template>
                </p>
                <TagEditor :entry="entry" />
                <!-- Only rated articles: others never reach Claude. -->
                <EntryFeedback
                    v-if="typeof entry.relevance === 'number'"
                    :entry="entry"
                />

                <div
                    v-if="audio"
                    class="mt-6 flex items-center gap-3 rounded-lg border border-border p-3"
                >
                    <Button
                        size="icon"
                        class="shrink-0 rounded-full"
                        :aria-label="
                            isCurrentEpisode && player.playing
                                ? $t('Pause')
                                : $t('Play episode')
                        "
                        @click="playEpisode"
                    >
                        <Pause v-if="isCurrentEpisode && player.playing" />
                        <Play v-else />
                    </Button>
                    <div class="min-w-0 text-sm">
                        <div class="font-medium">
                            <template v-if="isCurrentEpisode && player.playing">
                                {{ $t('Playing') }}
                            </template>
                            <template v-else-if="resumeAt">
                                {{
                                    $t('Continue at :time', {
                                        time: formatDuration(resumeAt),
                                    })
                                }}
                            </template>
                            <template v-else>{{ $t('Play episode') }}</template>
                        </div>
                        <div
                            class="flex items-center gap-1 text-muted-foreground"
                        >
                            <Headphones class="size-3.5" />
                            {{ $t('Podcast episode') }}
                            <template v-if="audioSize">
                                · {{ audioSize }}</template
                            >
                            <template v-if="!sync.online">
                                · {{ $t('needs a connection') }}</template
                            >
                        </div>
                    </div>
                </div>

                <div v-if="loading && !detail" class="mt-6 space-y-3">
                    <Skeleton class="h-4 w-full" />
                    <Skeleton class="h-4 w-11/12" />
                    <Skeleton class="h-4 w-4/5" />
                </div>
                <!-- Sanitized on the server (ContentSanitizer), images via the proxy. -->
                <div
                    v-else-if="contentHtml"
                    class="entry-content mt-6"
                    v-html="contentHtml"
                />
                <p v-else-if="entry.summary" class="mt-6">
                    {{ entry.summary }}
                </p>

                <div v-if="canLoadFullText" class="mt-8 flex justify-center">
                    <Button
                        variant="outline"
                        :disabled="loadingFullText"
                        @click="loadFullText"
                    >
                        <LoaderCircle
                            v-if="loadingFullText"
                            class="animate-spin"
                        />
                        <FileText v-else />
                        {{ $t('Load full text') }}
                    </Button>
                </div>
            </article>

            <div
                v-if="failed"
                class="px-4 py-12 text-center text-sm text-muted-foreground"
            >
                {{
                    sync.online
                        ? $t('Could not load the article.')
                        : $t('This article is not available offline.')
                }}
            </div>
        </div>
    </div>
</template>
