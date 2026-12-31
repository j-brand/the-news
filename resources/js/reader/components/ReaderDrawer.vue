<script setup lang="ts">
import {
    Bookmark,
    ChevronRight,
    Clapperboard,
    FolderPlus,
    Inbox,
    List,
    LogOut,
    Plus,
    Monitor,
    Moon,
    Newspaper,
    Rss,
    Search,
    Settings,
    Sparkles,
    Tag as TagIcon,
    Star,
    Sun,
    TriangleAlert,
    UserCog,
} from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { toast } from 'vue-sonner';
import { computed } from 'vue';
import AppLogoIcon from '@/components/AppLogoIcon.vue';
import { useAppearance } from '@/composables/useAppearance';
import { home } from '@/routes';
import { edit as profileEdit } from '@/routes/profile';
import { signOut } from '../api/client';
import { promptNewFolder } from '../lib/folders';
import { disablePush } from '../lib/push';
import { useNavigationStore } from '../stores/navigation';
import { useSyncStore } from '../stores/sync';
import { useUiStore } from '../stores/ui';
import DrawerLink from './DrawerLink.vue';
import SyncStatus from './SyncStatus.vue';

const emit = defineEmits<{ navigate: [] }>();

const navigation = useNavigationStore();
const ui = useUiStore();
const sync = useSyncStore();

/** A briefing this device has not marked as done (null: of "my feed"). */
function hasNewDigest(folderId: number | null): boolean {
    const digest = navigation.digestForFolder(folderId);

    return digest !== undefined && !ui.dismissedDigests.includes(digest.id);
}

/** A collapsed folder stands in for its feeds that bring no new articles. */
function hidesProblem(folderId: number): boolean {
    return (
        ui.collapsedFolders.includes(folderId) &&
        (navigation.subscriptionsByFolder.get(folderId) ?? []).some(
            (subscription) => navigation.deliveryProblem(subscription) !== null,
        )
    );
}

const { appearance, updateAppearance } = useAppearance();

const nextAppearance = computed(
    () =>
        ({
            light: { value: 'dark', icon: Moon, label: trans('Dark') },
            dark: { value: 'system', icon: Monitor, label: trans('System') },
            system: { value: 'light', icon: Sun, label: trans('Light') },
        }) as const,
);

const unfiled = computed(
    () => navigation.subscriptionsByFolder.get(null) ?? [],
);

/**
 * Sends pending changes first; offline they would be lost, so ask. The
 * server's logout response clears site data; the explicit cleanup covers
 * browsers that ignore Clear-Site-Data.
 */
async function logOut(): Promise<void> {
    if (sync.online) {
        await sync.flushNow();
    }

    if (
        sync.pending > 0 &&
        !window.confirm(trans('Unsent changes will be lost. Log out anyway?'))
    ) {
        return;
    }

    await disablePush().catch(() => {});

    try {
        await signOut();
    } catch {
        toast.error(trans('Logging out failed. Are you online?'));

        return;
    }

    await sync.clearLocalData();
    await Promise.all(
        ['images', 'reader-shell'].map((name) => caches.delete(name)),
    ).catch(() => {});
    window.location.assign(home.url());
}
</script>

<template>
    <nav class="flex h-full w-full flex-col">
        <div
            class="flex h-14 shrink-0 items-center gap-2.5 border-b border-sidebar-border px-5"
        >
            <AppLogoIcon class="size-7" />
            <span class="text-[15px] font-semibold tracking-tight">
                The News
            </span>
            <!-- On phones it leaves room for the close button of the drawer. -->
            <a
                href="/admin"
                class="-mr-3 ml-auto flex size-11 items-center justify-center rounded-md text-muted-foreground hover:bg-sidebar-accent hover:text-foreground max-lg:mr-6"
                :aria-label="$t('Administration')"
                :title="$t('Administration')"
            >
                <Settings class="size-5" />
            </a>
        </div>
        <!--
            On phones the footer scrolls with the list instead of taking up
            the lower part of the screen; on desktop it stays pinned.
        -->
        <div class="flex min-h-0 flex-1 flex-col max-lg:overflow-y-auto">
            <div class="flex-1 px-2 py-3 lg:min-h-0 lg:overflow-y-auto">
                <DrawerLink
                    :to="{ name: 'mine' }"
                    :label="$t('My feed')"
                    :count="navigation.unreadInMyFeed"
                    @navigate="emit('navigate')"
                >
                    <template #icon
                        ><Sparkles class="size-4 shrink-0 text-primary"
                    /></template>
                    <template v-if="hasNewDigest(null)" #after>
                        <Newspaper
                            class="size-3.5 shrink-0 text-primary"
                            :aria-label="$t('New briefing')"
                            role="img"
                        />
                    </template>
                </DrawerLink>
                <DrawerLink
                    :to="{ name: 'view', params: { view: 'unread' } }"
                    :label="$t('Unread')"
                    :count="navigation.totalUnread"
                    @navigate="emit('navigate')"
                >
                    <template #icon><Inbox class="size-4 shrink-0" /></template>
                </DrawerLink>
                <DrawerLink
                    :to="{ name: 'view', params: { view: 'all' } }"
                    :label="$t('All articles')"
                    @navigate="emit('navigate')"
                >
                    <template #icon><List class="size-4 shrink-0" /></template>
                </DrawerLink>
                <DrawerLink
                    :to="{ name: 'view', params: { view: 'starred' } }"
                    :label="$t('Starred')"
                    :count="navigation.counts.starred"
                    @navigate="emit('navigate')"
                >
                    <template #icon><Star class="size-4 shrink-0" /></template>
                </DrawerLink>
                <DrawerLink
                    :to="{ name: 'view', params: { view: 'later' } }"
                    :label="$t('Read later')"
                    :count="navigation.counts.read_later"
                    @navigate="emit('navigate')"
                >
                    <template #icon
                        ><Bookmark class="size-4 shrink-0"
                    /></template>
                </DrawerLink>
                <DrawerLink
                    v-if="navigation.cinema"
                    :to="{ name: 'cinema' }"
                    :label="$t('Cinema')"
                    @navigate="emit('navigate')"
                >
                    <template #icon
                        ><Clapperboard class="size-4 shrink-0"
                    /></template>
                </DrawerLink>

                <template v-if="navigation.savedSearches.length > 0">
                    <div
                        class="mt-4 mb-1 px-3 text-xs font-medium tracking-wide text-muted-foreground uppercase max-lg:text-[0.8125rem]"
                    >
                        {{ $t('Saved searches') }}
                    </div>
                    <DrawerLink
                        v-for="search in navigation.savedSearches"
                        :key="search.id"
                        :to="{
                            name: 'saved',
                            params: { savedSearchId: search.id },
                        }"
                        :label="search.name"
                        :count="navigation.unreadForSavedSearch(search.id)"
                        @navigate="emit('navigate')"
                    >
                        <template #icon
                            ><Search class="size-4 shrink-0"
                        /></template>
                    </DrawerLink>
                </template>

                <template v-if="navigation.tags.some((tag) => tag.id > 0)">
                    <div
                        class="mt-4 mb-1 px-3 text-xs font-medium tracking-wide text-muted-foreground uppercase max-lg:text-[0.8125rem]"
                    >
                        {{ $t('Tags') }}
                    </div>
                    <DrawerLink
                        v-for="tag in navigation.tags.filter((t) => t.id > 0)"
                        :key="tag.id"
                        :to="{ name: 'tag', params: { tagId: tag.id } }"
                        :label="tag.name"
                        :count="navigation.countForTag(tag.id)"
                        @navigate="emit('navigate')"
                    >
                        <template #icon>
                            <TagIcon
                                class="size-4 shrink-0"
                                :style="
                                    tag.color ? { color: tag.color } : undefined
                                "
                            />
                        </template>
                    </DrawerLink>
                </template>

                <div
                    class="mt-4 mb-1 flex items-center px-3 text-xs font-medium tracking-wide text-muted-foreground uppercase max-lg:text-[0.8125rem]"
                >
                    <span class="flex-1">{{ $t('Feeds') }}</span>
                    <button
                        type="button"
                        class="rounded p-1 hover:bg-sidebar-accent max-lg:p-2"
                        :aria-label="$t('Add feed')"
                        @click="ui.openAddFeed()"
                    >
                        <Plus class="size-4 max-lg:size-5" />
                    </button>
                    <button
                        type="button"
                        class="rounded p-1 hover:bg-sidebar-accent disabled:opacity-50 max-lg:p-2"
                        :aria-label="$t('New folder')"
                        :title="$t('New folder')"
                        :disabled="!sync.online"
                        @click="promptNewFolder"
                    >
                        <FolderPlus class="size-4 max-lg:size-5" />
                    </button>
                </div>

                <div v-for="folder in navigation.folders" :key="folder.id">
                    <div class="flex items-center">
                        <button
                            type="button"
                            class="flex size-(--drawer-item-size) shrink-0 items-center justify-center rounded-md hover:bg-sidebar-accent/70"
                            :aria-label="$t('Toggle folder')"
                            :aria-expanded="
                                !ui.collapsedFolders.includes(folder.id)
                            "
                            @click="ui.toggleFolder(folder.id)"
                        >
                            <ChevronRight
                                class="size-4 transition-transform max-lg:size-5"
                                :class="{
                                    'rotate-90': !ui.collapsedFolders.includes(
                                        folder.id,
                                    ),
                                }"
                            />
                        </button>
                        <DrawerLink
                            class="flex-1 pl-1"
                            :to="{
                                name: 'folder',
                                params: { folderId: folder.id },
                            }"
                            :label="folder.name"
                            :count="navigation.unreadForFolder(folder.id)"
                            :dot="navigation.folderUsesDot(folder.id)"
                            @navigate="emit('navigate')"
                        >
                            <template #after>
                                <TriangleAlert
                                    v-if="hidesProblem(folder.id)"
                                    class="size-3.5 shrink-0 text-amber-600 dark:text-amber-500"
                                    :aria-label="
                                        $t('A feed brings no new articles')
                                    "
                                    role="img"
                                />
                                <Newspaper
                                    v-if="hasNewDigest(folder.id)"
                                    class="size-3.5 shrink-0 text-primary"
                                    :aria-label="$t('New briefing')"
                                    role="img"
                                />
                            </template>
                        </DrawerLink>
                    </div>
                    <div
                        v-if="!ui.collapsedFolders.includes(folder.id)"
                        class="ml-6 border-l border-sidebar-border pl-1"
                    >
                        <DrawerLink
                            v-for="subscription in navigation.subscriptionsByFolder.get(
                                folder.id,
                            ) ?? []"
                            :key="subscription.id"
                            :to="{
                                name: 'feed',
                                params: { feedId: subscription.feed_id },
                            }"
                            :label="subscription.title"
                            :icon-url="subscription.icon_url"
                            :count="
                                navigation.unreadForFeed(subscription.feed_id)
                            "
                            :dot="navigation.folderUsesDot(folder.id)"
                            :muted="subscription.health === 'dead'"
                            @navigate="emit('navigate')"
                        >
                            <template #icon
                                ><Rss class="size-4 shrink-0"
                            /></template>
                            <template
                                v-if="navigation.deliveryProblem(subscription)"
                                #after
                            >
                                <TriangleAlert
                                    class="size-3.5 shrink-0 text-amber-600 dark:text-amber-500"
                                    :aria-label="$t('Brings no new articles')"
                                    role="img"
                                />
                            </template>
                        </DrawerLink>
                    </div>
                </div>

                <DrawerLink
                    v-for="subscription in unfiled"
                    :key="subscription.id"
                    :to="{
                        name: 'feed',
                        params: { feedId: subscription.feed_id },
                    }"
                    :label="subscription.title"
                    :icon-url="subscription.icon_url"
                    :count="navigation.unreadForFeed(subscription.feed_id)"
                    :muted="subscription.health === 'dead'"
                    @navigate="emit('navigate')"
                >
                    <template #icon><Rss class="size-4 shrink-0" /></template>
                    <template
                        v-if="navigation.deliveryProblem(subscription)"
                        #after
                    >
                        <TriangleAlert
                            class="size-3.5 shrink-0 text-amber-600 dark:text-amber-500"
                            :aria-label="$t('Brings no new articles')"
                            role="img"
                        />
                    </template>
                </DrawerLink>

                <p
                    v-if="
                        navigation.loaded &&
                        navigation.subscriptions.length === 0
                    "
                    class="px-3 py-2 text-sm text-muted-foreground"
                >
                    {{ $t('No feeds yet. Add some in the administration.') }}
                </p>
            </div>

            <SyncStatus class="border-t border-border" />
            <div
                class="border-t border-border px-2 py-2 text-sm max-lg:text-base"
            >
                <button
                    type="button"
                    class="flex min-h-10 w-full items-center gap-3 rounded-md px-3 hover:bg-sidebar-accent max-lg:min-h-12"
                    @click="updateAppearance(nextAppearance[appearance].value)"
                >
                    <component
                        :is="nextAppearance[appearance].icon"
                        class="size-4 max-lg:size-5"
                    />
                    {{ nextAppearance[appearance].label }}
                </button>
                <a
                    :href="profileEdit.url()"
                    class="flex min-h-10 items-center gap-3 rounded-md px-3 hover:bg-sidebar-accent max-lg:min-h-12"
                >
                    <UserCog class="size-4 max-lg:size-5" />
                    {{ $t('Account') }}
                </a>
                <button
                    type="button"
                    class="flex min-h-10 w-full items-center gap-3 rounded-md px-3 hover:bg-sidebar-accent max-lg:min-h-12"
                    @click="logOut"
                >
                    <LogOut class="size-4 max-lg:size-5" />
                    {{ $t('Log out') }}
                </button>
            </div>
        </div>
    </nav>
</template>
