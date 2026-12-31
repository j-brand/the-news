<script setup lang="ts">
import { CloudOff, Menu, RotateCw, Search } from '@lucide/vue';
import { useTitle } from '@vueuse/core';
import { trans } from 'laravel-vue-i18n';
import { computed, watch } from 'vue';
import { useRoute } from 'vue-router';
import { Button } from '@/components/ui/button';
import type { EntryView, ViewMode } from '../api/types';
import DigestCard from '../components/DigestCard.vue';
import EntryList from '../components/EntryList.vue';
import FeedNotice from '../components/FeedNotice.vue';
import ListMenu from '../components/ListMenu.vue';
import SplitLayout from '../components/SplitLayout.vue';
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
/** Lists with a "show read articles" toggle (the built-in lists have their own views). */
const canShowRead = computed(
    () =>
        scope.value.my_feed === true ||
        scope.value.feed_id !== undefined ||
        scope.value.folder_id !== undefined ||
        scope.value.saved_search_id !== undefined,
);

/** A feed's own view (set in the admin) wins over the default. */
const viewMode = computed<ViewMode>(
    () =>
        (scope.value.feed_id !== undefined
            ? navigation.subscriptionForFeed(scope.value.feed_id)?.view_mode
            : null) ?? ui.viewMode,
);

const viewTitles = computed<Record<EntryView, string>>(() => ({
    all: trans('All articles'),
    unread: trans('Unread'),
    starred: trans('Starred'),
    later: trans('Read later'),
}));

const title = computed(() => {
    if (scope.value.my_feed) {
        return trans('My feed');
    }

    if (scope.value.feed_id !== undefined) {
        return navigation.subscriptionForFeed(scope.value.feed_id)?.title ?? '';
    }

    if (scope.value.folder_id !== undefined) {
        return navigation.folderName(scope.value.folder_id) ?? '';
    }

    if (scope.value.saved_search_id !== undefined) {
        return navigation.savedSearchName(scope.value.saved_search_id) ?? '';
    }

    if (scope.value.tag_id !== undefined) {
        return navigation.tagName(scope.value.tag_id) ?? '';
    }

    return viewTitles.value[scope.value.view];
});

const count = computed(() => {
    if (scope.value.tag_id !== undefined) {
        return navigation.countForTag(scope.value.tag_id);
    }

    switch (scope.value.view) {
        case 'starred':
            return navigation.counts.starred;
        case 'later':
            return navigation.counts.read_later;
        default:
            // Folders set to a dot show no number in the header either.
            return navigation.showsDot(scope.value)
                ? 0
                : navigation.unreadForScope(scope.value);
    }
});

useTitle(
    computed(() => (title.value ? `${title.value} · The News` : 'The News')),
);

// Route changes inside the same list (opening an article) keep the list as it is.
watch(scope, (next) => void entries.open(next), { immediate: true });
watch(
    () => [ui.order, ui.importantOnly],
    () => void entries.open(scope.value, true),
);

async function refresh(): Promise<void> {
    await sync.refresh();
    await entries.open(scope.value, true);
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
            <h1 class="min-w-0 flex-1 truncate px-2 font-semibold">
                {{ title }}
                <span
                    v-if="count"
                    class="ml-1 text-sm font-normal text-muted-foreground tabular-nums"
                >
                    {{ count }}
                </span>
            </h1>
            <Button
                variant="ghost"
                size="icon"
                as-child
                :aria-label="$t('Search')"
            >
                <RouterLink :to="{ name: 'search' }">
                    <Search />
                </RouterLink>
            </Button>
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
            <ListMenu
                :can-show-read="canShowRead"
                :feed-id="scope.feed_id"
                :folder-id="scope.folder_id"
            />
        </template>

        <EntryList class="flex-1" :mode="viewMode">
            <template v-if="scope.folder_id !== undefined" #before>
                <DigestCard :folder-id="scope.folder_id" />
            </template>
            <template v-else-if="scope.feed_id !== undefined" #before>
                <FeedNotice :feed-id="scope.feed_id!" />
            </template>
            <template v-else-if="scope.my_feed" #before>
                <DigestCard :folder-id="null" />
                <p
                    v-if="!navigation.hasMyFeed"
                    class="mx-4 my-6 text-sm text-muted-foreground"
                >
                    {{
                        $t(
                            'My feed shows the important articles of folders Claude rates. Turn on rating for a folder in the administration.',
                        )
                    }}
                </p>
            </template>
        </EntryList>
    </SplitLayout>
</template>
