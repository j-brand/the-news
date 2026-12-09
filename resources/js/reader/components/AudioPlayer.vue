<script setup lang="ts">
import { LoaderCircle, Pause, Play, RotateCcw, RotateCw, X } from '@lucide/vue';
import { computed } from 'vue';
import { useRouter } from 'vue-router';
import { Button } from '@/components/ui/button';
import { formatDuration, nextRate } from '../lib/player';
import { usePlayerStore } from '../stores/player';

const player = usePlayerStore();
const router = useRouter();

const episode = computed(() => player.episode);
const rateLabel = computed(() => `${player.rate}×`.replace('.', ','));

function onSeek(event: Event): void {
    player.seekTo(Number((event.target as HTMLInputElement).value));
}

function openEpisode(): void {
    if (episode.value) {
        void router.push({
            name: 'feed.entry',
            params: {
                feedId: episode.value.feed_id,
                entryId: episode.value.entry_id,
            },
        });
    }
}
</script>

<template>
    <div
        v-if="episode"
        class="shrink-0 border-t border-border bg-sidebar px-2 pt-1 pb-2"
        role="region"
        :aria-label="$t('Podcast player')"
    >
        <div
            class="flex items-center gap-2 px-1 text-xs text-muted-foreground tabular-nums"
        >
            <span class="w-14 text-right">{{
                formatDuration(player.currentTime)
            }}</span>
            <input
                type="range"
                class="h-1 min-w-0 flex-1 cursor-pointer accent-primary"
                min="0"
                :max="player.duration ?? 0"
                step="1"
                :value="player.currentTime"
                :disabled="player.duration === null"
                :aria-label="$t('Position')"
                @input="onSeek"
            />
            <span class="w-14">{{ formatDuration(player.duration) }}</span>
        </div>

        <div class="mt-1 flex items-center gap-1">
            <Button
                variant="ghost"
                size="icon"
                :aria-label="$t('Back 15 seconds')"
                @click="player.seekBy(-15)"
            >
                <RotateCcw />
            </Button>
            <Button
                size="icon"
                class="rounded-full"
                :aria-label="player.playing ? $t('Pause') : $t('Play')"
                @click="player.toggle()"
            >
                <LoaderCircle
                    v-if="player.loading && player.playing"
                    class="animate-spin"
                />
                <Pause v-else-if="player.playing" />
                <Play v-else />
            </Button>
            <Button
                variant="ghost"
                size="icon"
                :aria-label="$t('Forward 30 seconds')"
                @click="player.seekBy(30)"
            >
                <RotateCw />
            </Button>

            <button
                type="button"
                class="min-w-0 flex-1 px-2 text-left"
                :title="episode.title"
                @click="openEpisode"
            >
                <span class="block truncate text-sm font-medium">{{
                    episode.title
                }}</span>
                <span class="block truncate text-xs text-muted-foreground">{{
                    episode.feed_title
                }}</span>
            </button>

            <Button
                variant="ghost"
                size="sm"
                class="w-14 tabular-nums"
                :aria-label="$t('Playback speed')"
                @click="player.rate = nextRate(player.rate)"
            >
                {{ rateLabel }}
            </Button>
            <Button
                variant="ghost"
                size="icon"
                :aria-label="$t('Close player')"
                @click="player.close()"
            >
                <X />
            </Button>
        </div>
    </div>
</template>
