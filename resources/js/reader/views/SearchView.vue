<script setup lang="ts">
import { BookmarkPlus, Menu } from '@lucide/vue';
import { useTitle } from '@vueuse/core';
import { trans } from 'laravel-vue-i18n';
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { toast } from 'vue-sonner';
import { Button } from '@/components/ui/button';
import { ApiError, saveSearch } from '../api/client';
import EntryList from '../components/EntryList.vue';
import SplitLayout from '../components/SplitLayout.vue';
import { useEntriesStore } from '../stores/entries';
import { useSyncStore } from '../stores/sync';
import { useUiStore } from '../stores/ui';

const route = useRoute();
const router = useRouter();
const entries = useEntriesStore();
const sync = useSyncStore();
const ui = useUiStore();

const query = computed(() =>
    typeof route.query.q === 'string' ? route.query.q.trim() : '',
);
const input = ref(query.value);
const field = ref<HTMLInputElement | null>(null);

useTitle(computed(() => `${trans('Search')} · the-news`));

watch(
    query,
    (q) => {
        input.value = q;

        if (q.length >= 2) {
            void entries.openSearch(q);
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
        void router.replace({ name: 'search', query: { q } });
        field.value?.blur();
    }
}

async function save(): Promise<void> {
    const name = window.prompt(trans('Name of the saved search'), query.value);

    if (!name?.trim()) {
        return;
    }

    try {
        const saved = await saveSearch(name.trim(), query.value);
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
