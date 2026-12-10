<script setup lang="ts">
import { ChevronRight, Newspaper } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { listRouteName } from '../router';
import { Button } from '@/components/ui/button';
import { formatRelative, formatTime } from '../lib/time';
import { useNavigationStore } from '../stores/navigation';
import { useUiStore } from '../stores/ui';
import DigestSources from './DigestSources.vue';

/** Headlines shown before "more". */
const SHOWN = 5;

/** null: the briefing of "my feed". */
const props = defineProps<{ folderId: number | null }>();

const route = useRoute();
const navigation = useNavigationStore();
const ui = useUiStore();

/** The folder's newest briefing, unless marked as done on this device. */
const digest = computed(() => {
    const newest = navigation.digestForFolder(props.folderId);

    return newest && !ui.dismissedDigests.includes(newest.id)
        ? newest
        : undefined;
});

const openItem = ref<number | null>(null);
const showAll = ref(false);
const items = computed(() =>
    showAll.value
        ? (digest.value?.items ?? [])
        : (digest.value?.items.slice(0, SHOWN) ?? []),
);

watch(
    () => digest.value?.id,
    () => {
        openItem.value = null;
        showAll.value = false;
    },
);

/** The list's briefing route, without an article that may be open beside it. */
const digestRoute = computed(() => {
    const { entryId: _entryId, ...params } = route.params;

    return {
        name: `${listRouteName(route)}.digest`,
        params: { ...params, digestId: digest.value?.id },
        query: route.query,
    };
});

function toggle(index: number): void {
    openItem.value = openItem.value === index ? null : index;
}
</script>

<template>
    <section
        v-if="digest"
        class="m-3 rounded-lg border border-border bg-muted/40"
        :aria-label="$t('Briefing')"
    >
        <div class="flex items-center gap-2 py-1.5 pr-2 pl-4">
            <Newspaper class="size-4 shrink-0 text-primary" />
            <h2 class="shrink-0 text-sm font-semibold">
                {{
                    $t('Briefing of :time', {
                        time: formatTime(digest.created_at),
                    })
                }}
            </h2>
            <span class="min-w-0 flex-1 truncate text-xs text-muted-foreground">
                {{ formatRelative(digest.created_at) }}
            </span>
            <Button
                variant="ghost"
                size="sm"
                class="h-7 shrink-0"
                @click="ui.dismissDigest(digest.id)"
            >
                {{ $t('Done') }}
            </Button>
        </div>

        <ol class="border-t border-border/60 px-2 py-1">
            <li v-for="(item, i) in items" :key="i">
                <button
                    type="button"
                    class="flex w-full items-start gap-1.5 rounded-md px-2 py-1.5 text-left text-sm hover:bg-muted"
                    :aria-expanded="openItem === i"
                    @click="toggle(i)"
                >
                    <ChevronRight
                        class="mt-0.5 size-4 shrink-0 text-muted-foreground transition-transform"
                        :class="{ 'rotate-90': openItem === i }"
                    />
                    <span :class="{ 'font-medium': openItem === i }">
                        {{ item.headline }}
                    </span>
                </button>
                <div v-if="openItem === i" class="pr-2 pb-2 pl-8">
                    <p class="text-sm leading-relaxed text-muted-foreground">
                        {{ item.text }}
                    </p>
                    <DigestSources :item="item" />
                </div>
            </li>
        </ol>

        <div
            class="flex items-center gap-3 border-t border-border/60 px-4 py-2 text-xs"
        >
            <button
                v-if="!showAll && digest.items.length > SHOWN"
                type="button"
                class="text-muted-foreground hover:text-foreground"
                @click="showAll = true"
            >
                {{
                    $t('+ :count more', {
                        count: String(digest.items.length - SHOWN),
                    })
                }}
            </button>
            <RouterLink
                :to="digestRoute"
                class="ml-auto font-medium text-primary hover:underline"
            >
                {{ $t('Read the whole briefing') }}
            </RouterLink>
        </div>
    </section>
</template>
