<script setup lang="ts">
import { CloudOff, Menu, RotateCw } from '@lucide/vue';
import { useTitle } from '@vueuse/core';
import { trans } from 'laravel-vue-i18n';
import { computed, watch } from 'vue';
import { useRoute } from 'vue-router';
import { Button } from '@/components/ui/button';
import type { EntryView } from '../api/types';
import EntryList from '../components/EntryList.vue';
import ListMenu from '../components/ListMenu.vue';
import { scopeFromRoute } from '../router';
import { useEntriesStore } from '../stores/entries';
import { useNavigationStore } from '../stores/navigation';
import { useSyncStore } from '../stores/sync';
import { useUiStore } from '../stores/ui';

const route = useRoute();
const entries = useEntriesStore();
const navigation = useNavigationStore();
const ui = useUiStore();
const sync = useSyncStore();

const scope = computed(() => scopeFromRoute(route, ui.showRead));
const isFeedOrFolder = computed(
    () =>
        scope.value.feed_id !== undefined ||
        scope.value.folder_id !== undefined,
);
const entryOpen = computed(() => route.params.entryId !== undefined);

const viewTitles = computed<Record<EntryView, string>>(() => ({
    all: trans('All articles'),
    unread: trans('Unread'),
    starred: trans('Starred'),
    later: trans('Read later'),
}));

const title = computed(() => {
    if (scope.value.feed_id !== undefined) {
        return navigation.subscriptionForFeed(scope.value.feed_id)?.title ?? '';
    }

    if (scope.value.folder_id !== undefined) {
        return navigation.folderName(scope.value.folder_id) ?? '';
    }

    return viewTitles.value[scope.value.view];
});

const count = computed(() => {
    switch (scope.value.view) {
        case 'starred':
            return navigation.counts.starred;
        case 'later':
            return navigation.counts.read_later;
        default:
            return navigation.unreadForScope(scope.value);
    }
});

useTitle(
    computed(() => (title.value ? `${title.value} · the-news` : 'the-news')),
);

// Route changes inside the same list (opening an article) keep the list as it is.
watch(scope, (next) => void entries.open(next), { immediate: true });
watch(
    () => ui.order,
    () => void entries.open(scope.value, true),
);

async function refresh(): Promise<void> {
    await sync.sync();
    await entries.open(scope.value, true);
}
</script>

<template>
    <div class="relative flex min-w-0 flex-1">
        <section
            class="flex min-w-0 flex-1 flex-col border-r border-border lg:w-[26rem] lg:flex-none"
        >
            <header
                class="flex h-14 shrink-0 items-center gap-1 border-b border-border px-2"
            >
                <Button
                    variant="ghost"
                    size="icon"
                    class="lg:hidden"
                    :aria-label="$t('Open menu')"
                    @click="ui.drawerOpen = true"
                >
                    <Menu />
                </Button>
                <h1 class="min-w-0 flex-1 truncate px-2 font-semibold">
                    {{ title }}
                    <span
                        v-if="count"
                        class="ml-1 text-sm font-normal text-muted-foreground tabular-nums"
                    >
                        {{ count }}
                    </span>
                </h1>
                <CloudOff
                    v-if="!sync.online"
                    class="size-4 text-muted-foreground"
                    :aria-label="$t('Offline')"
                />
                <Button
                    v-else
                    variant="ghost"
                    size="icon"
                    :aria-label="$t('Refresh')"
                    @click="refresh"
                >
                    <RotateCw
                        :class="{
                            'animate-spin': entries.loading || sync.running,
                        }"
                    />
                </Button>
                <ListMenu :can-show-read="isFeedOrFolder" />
            </header>
            <EntryList class="flex-1" />
        </section>

        <!-- On phones the article covers the list, so its scroll position survives. -->
        <section
            v-if="entryOpen"
            class="fixed inset-0 z-20 flex min-w-0 flex-col bg-background lg:static lg:z-auto lg:flex-1"
        >
            <RouterView />
        </section>
        <section
            v-else
            class="hidden flex-1 items-center justify-center text-sm text-muted-foreground lg:flex"
        >
            {{ $t('Select an article') }}
        </section>
    </div>
</template>
