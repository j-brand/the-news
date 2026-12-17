<script setup lang="ts">
import { ThumbsDown, ThumbsUp } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import type { Entry } from '../api/types';
import { useEntriesStore } from '../stores/entries';

/**
 * Claude's rating of a rated article and the reader's verdict on it ("more /
 * less like this"), which Claude takes into account for new articles.
 */
defineProps<{ entry: Entry }>();

const entries = useEntriesStore();
</script>

<template>
    <div
        class="mt-3 flex flex-wrap items-center gap-2 text-sm text-muted-foreground"
    >
        <span class="mr-1">
            {{
                $t('Claude: relevance :value of 3', {
                    value: String(entry.relevance),
                })
            }}<template v-if="entry.topic"> · {{ entry.topic }}</template>
        </span>
        <Button
            variant="outline"
            size="sm"
            :aria-pressed="entry.feedback === 1"
            :title="$t('Claude rates similar new articles higher')"
            @click="entries.toggleFeedback(entry, 1)"
        >
            <ThumbsUp
                :class="{
                    'fill-current text-emerald-600': entry.feedback === 1,
                }"
            />
            {{ $t('More like this') }}
        </Button>
        <Button
            variant="outline"
            size="sm"
            :aria-pressed="entry.feedback === -1"
            :title="$t('Claude rates similar new articles lower')"
            @click="entries.toggleFeedback(entry, -1)"
        >
            <ThumbsDown
                :class="{
                    'fill-current text-rose-600': entry.feedback === -1,
                }"
            />
            {{ $t('Less like this') }}
        </Button>
    </div>
</template>
