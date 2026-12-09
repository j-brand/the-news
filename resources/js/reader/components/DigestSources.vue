<script setup lang="ts">
import { ChevronRight } from '@lucide/vue';
import { computed } from 'vue';
import { useRoute } from 'vue-router';
import type { Digest } from '../api/types';
import { listRouteName } from '../router';
import { useNavigationStore } from '../stores/navigation';

const props = defineProps<{ item: Digest['items'][number] }>();

const route = useRoute();
const navigation = useNavigationStore();

/** Older bootstraps carry only the ids. */
const sources = computed(
    () =>
        props.item.sources ??
        props.item.entry_ids.map((entryId) => ({
            entry_id: entryId,
            feed_id: null,
            title: null,
        })),
);

function feedName(feedId: number | null): string | null {
    return feedId === null
        ? null
        : (navigation.subscriptionForFeed(feedId)?.title ?? null);
}

function entryLink(entryId: number) {
    const { digestId: _digestId, entryId: _entryId, ...params } = route.params;

    return {
        name: `${listRouteName(route)}.entry`,
        params: { ...params, entryId },
        query: route.query,
    };
}
</script>

<template>
    <details v-if="sources.length > 0" class="group/sources mt-1.5">
        <summary
            class="flex cursor-pointer list-none items-center gap-1 text-xs text-muted-foreground select-none hover:text-foreground [&::-webkit-details-marker]:hidden"
        >
            <ChevronRight
                class="size-3.5 transition-transform group-open/sources:rotate-90"
            />
            {{ $t('Sources (:count)', { count: String(sources.length) }) }}
        </summary>
        <ul class="mt-1.5 space-y-1.5 pl-4.5 text-xs">
            <li v-for="(source, n) in sources" :key="source.entry_id">
                <RouterLink
                    :to="entryLink(source.entry_id)"
                    class="group/link block min-w-0 leading-snug"
                >
                    <span class="block truncate font-medium text-primary">
                        {{
                            feedName(source.feed_id) ??
                            $t('Source :n', { n: String(n + 1) })
                        }}
                    </span>
                    <span
                        v-if="source.title"
                        class="line-clamp-2 text-muted-foreground group-hover/link:text-foreground"
                    >
                        {{ source.title }}
                    </span>
                </RouterLink>
            </li>
        </ul>
    </details>
</template>
