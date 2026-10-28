<script setup lang="ts">
import { BookmarkPlus, Menu } from '@lucide/vue';
import { useTitle } from '@vueuse/core';
import { trans } from 'laravel-vue-i18n';
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { toast } from 'vue-sonner';
import { Button } from '@/components/ui/button';
import { ApiError, saveSearch } from '../api/client';
import type { SearchFilters } from '../api/types';
import EntryList from '../components/EntryList.vue';
import SplitLayout from '../components/SplitLayout.vue';
import { useEntriesStore } from '../stores/entries';
import { useNavigationStore } from '../stores/navigation';
import { useSyncStore } from '../stores/sync';
import { useUiStore } from '../stores/ui';

const route = useRoute();
const router = useRouter();
const entries = useEntriesStore();
const sync = useSyncStore();
const ui = useUiStore();

const navigation = useNavigationStore();

const query = computed(() =>
    typeof route.query.q === 'string' ? route.query.q.trim() : '',
);
const input = ref(query.value);
const field = ref<HTMLInputElement | null>(null);

/** Filters live in the URL (feed, folder, days), so they survive opening an article. */
const filters = computed<SearchFilters>(() => {
    const number = (value: unknown) =>
        typeof value === 'string' && /^\d+$/.test(value)
            ? Number(value)
            : undefined;

    return Object.fromEntries(
        Object.entries({
            feed_id: number(route.query.feed),
            folder_id: number(route.query.folder),
            max_age_days: number(route.query.days),
        }).filter(([, value]) => value !== undefined),
    );
});
const where = computed({
    get: () =>
        filters.value.feed_id !== undefined
            ? `feed:${filters.value.feed_id}`
            : filters.value.folder_id !== undefined
              ? `folder:${filters.value.folder_id}`
              : '',
    set: (value: string) => {
        const [kind, id] = value.split(':');
        applyFilters({
            feed: kind === 'feed' ? id : undefined,
            folder: kind === 'folder' ? id : undefined,
        });
    },
});
const days = computed({
    get: () => String(filters.value.max_age_days ?? ''),
    set: (value: string) => applyFilters({ days: value || undefined }),
});

function applyFilters(changes: Record<string, string | undefined>): void {
    const next = { ...route.query, ...changes };
    void router.replace({
        name: 'search',
        query: Object.fromEntries(
            Object.entries(next).filter(([, v]) => v !== undefined && v !== ''),
        ),
    });
}

useTitle(computed(() => `${trans('Search')} · the-news`));

watch(
    [query, filters],
    ([q, active]) => {
        input.value = q;

        if (q.length >= 2) {
            void entries.openSearch(q, active);
        }
    },
    { immediate: true },
);

onMounted(() => {
    if (!query.value) {
        field.value?.focus();
    }
});

function submit(): void {
    const q = input.value.trim();

    if (q.length >= 2) {
        void router.replace({ name: 'search', query: { ...route.query, q } });
        field.value?.blur();
    }
}

async function save(): Promise<void> {
    const name = window.prompt(trans('Name of the saved search'), query.value);

    if (!name?.trim()) {
        return;
    }

    try {
        const saved = await saveSearch(name.trim(), query.value, filters.value);
        await sync.sync();
        toast.success(trans('Search saved.'));
        await router.push({
            name: 'saved',
            params: { savedSearchId: saved.id },
        });
    } catch (error) {
        toast.error(
            error instanceof ApiError && error.status === 422
                ? trans('A saved search with this name already exists.')
                : trans('The change could not be saved.'),
        );
    }
}
</script>

<template>
    <SplitLayout>
        <template #header>
            <Button
                variant="ghost"
                size="icon"
                class="lg:hidden"
                :aria-label="$t('Open menu')"
                @click="ui.drawerOpen = true"
            >
                <Menu />
            </Button>
            <form class="min-w-0 flex-1" role="search" @submit.prevent="submit">
                <input
                    ref="field"
                    v-model="input"
                    type="search"
                    enterkeyhint="search"
                    class="h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm outline-none focus-visible:ring-2 focus-visible:ring-ring/50"
                    :placeholder="$t('Search articles')"
                    :aria-label="$t('Search articles')"
                />
            </form>
            <Button
                v-if="query && sync.online"
                variant="ghost"
                size="icon"
                :aria-label="$t('Save search')"
                @click="save"
            >
                <BookmarkPlus />
            </Button>
        </template>

        <div
            v-if="sync.online"
            class="flex gap-2 border-b border-border px-3 py-2 text-sm"
        >
            <select
                v-model="where"
                class="h-8 min-w-0 flex-1 rounded-md border border-input bg-transparent px-2"
                :aria-label="$t('Search in')"
            >
                <option value="">{{ $t('All feeds') }}</option>
                <optgroup
                    v-if="navigation.folders.length"
                    :label="$t('Folders')"
                >
                    <option
                        v-for="folder in navigation.folders"
                        :key="folder.id"
                        :value="`folder:${folder.id}`"
                    >
                        {{ folder.name }}
                    </option>
                </optgroup>
                <optgroup :label="$t('Feeds')">
                    <option
                        v-for="subscription in navigation.subscriptions"
                        :key="subscription.id"
                        :value="`feed:${subscription.feed_id}`"
                    >
                        {{ subscription.title }}
                    </option>
                </optgroup>
            </select>
            <select
                v-model="days"
                class="h-8 rounded-md border border-input bg-transparent px-2"
                :aria-label="$t('Time window')"
            >
                <option value="">{{ $t('Any time') }}</option>
                <option value="7">{{ $t('Last 7 days') }}</option>
                <option value="30">{{ $t('Last 30 days') }}</option>
            </select>
        </div>

        <p
            v-if="!sync.online"
            class="px-4 py-12 text-center text-sm text-muted-foreground"
        >
            {{ $t('Search is only available online.') }}
        </p>
        <p
            v-else-if="!query"
            class="px-4 py-12 text-center text-sm text-muted-foreground"
        >
            {{
                $t(
                    'Words are combined with AND. "Exact phrase", word OR word, -excluded.',
                )
            }}
        </p>
        <EntryList v-else class="flex-1" mode="list" />
    </SplitLayout>
</template>
