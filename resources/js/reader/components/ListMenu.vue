<script setup lang="ts">
import { CheckCheck, EllipsisVertical } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import { useRouter } from 'vue-router';
import { toast } from 'vue-sonner';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuCheckboxItem,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuRadioGroup,
    DropdownMenuRadioItem,
    DropdownMenuSeparator,
    DropdownMenuSub,
    DropdownMenuSubContent,
    DropdownMenuSubTrigger,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { unsubscribe, updateFolder, updateSubscription } from '../api/client';
import { promptNewFolder } from '../lib/folders';
import { useEntriesStore } from '../stores/entries';
import { useNavigationStore } from '../stores/navigation';
import { useSyncStore } from '../stores/sync';
import { useUiStore } from '../stores/ui';
import ExpiryMenu from './ExpiryMenu.vue';

const props = defineProps<{
    canShowRead: boolean;
    feedId?: number;
    folderId?: number;
}>();

const entries = useEntriesStore();
const ui = useUiStore();
const navigation = useNavigationStore();
const sync = useSyncStore();
const router = useRouter();

const subscription = computed(() =>
    props.feedId !== undefined
        ? navigation.subscriptionForFeed(props.feedId)
        : undefined,
);

const folder = computed(() =>
    props.folderId !== undefined
        ? navigation.folders.find((f) => f.id === props.folderId)
        : undefined,
);

async function setFolderDot(dot: boolean): Promise<void> {
    const current = folder.value;

    if (current) {
        await changeFeed(() =>
            updateFolder(current.id, {
                unread_indicator: dot ? 'dot' : 'count',
            }),
        );
    }
}

/** What applies to the feed without an expiry of its own: its folder's, else the default. */
const inheritedExpiry = computed(
    () =>
        navigation.folders.find((f) => f.id === subscription.value?.folder_id)
            ?.expire_hours ?? navigation.defaultExpiry,
);

async function setExpiry(
    hours: number | null,
    inherited: number | null,
    update: () => Promise<unknown>,
): Promise<void> {
    if ((await changeFeed(update)) && (hours ?? inherited)) {
        toast.success(
            trans('Saved. Expired articles will soon count as read.'),
        );
    }
}

/** Feed changes go straight to the server (online only), then a sync updates the drawer. */
async function changeFeed(change: () => Promise<unknown>): Promise<boolean> {
    try {
        await change();
        await sync.sync();

        return true;
    } catch {
        toast.error(trans('The change could not be saved.'));

        return false;
    }
}

async function rename(): Promise<void> {
    const current = subscription.value;
    const name = current
        ? window.prompt(trans('New name of the feed'), current.title)
        : null;

    if (current && name !== null) {
        await changeFeed(() =>
            updateSubscription(current.id, {
                title_override: name.trim() || null,
            }),
        );
    }
}

async function moveTo(folderId: string): Promise<void> {
    const current = subscription.value;

    if (current) {
        await changeFeed(() =>
            updateSubscription(current.id, {
                folder_id: folderId === '' ? null : Number(folderId),
            }),
        );
    }
}

async function moveToNewFolder(): Promise<void> {
    const folderId = await promptNewFolder();

    if (folderId !== null) {
        await moveTo(String(folderId));
    }
}

async function remove(): Promise<void> {
    const current = subscription.value;

    if (
        current &&
        window.confirm(
            trans('Unsubscribe from ":feed"?', { feed: current.title }),
        )
    ) {
        if (await changeFeed(() => unsubscribe(current.id))) {
            await router.push({ name: 'view', params: { view: 'unread' } });
        }
    }
}
</script>

<template>
    <Button
        variant="ghost"
        size="icon"
        :aria-label="$t('Mark all as read')"
        @click="entries.markAllRead()"
    >
        <CheckCheck />
    </Button>
    <DropdownMenu>
        <DropdownMenuTrigger as-child>
            <Button
                variant="ghost"
                size="icon"
                :aria-label="$t('List options')"
            >
                <EllipsisVertical />
            </Button>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="end" class="w-60">
            <DropdownMenuLabel class="text-xs text-muted-foreground">
                {{ $t('Mark as read') }}
            </DropdownMenuLabel>
            <DropdownMenuItem @select="entries.markAllRead()">
                {{ $t('All articles in this list') }}
            </DropdownMenuItem>
            <DropdownMenuItem @select="entries.markAllRead(1)">
                {{ $t('Older than one day') }}
            </DropdownMenuItem>
            <DropdownMenuItem @select="entries.markAllRead(7)">
                {{ $t('Older than one week') }}
            </DropdownMenuItem>
            <DropdownMenuItem @select="entries.markAllRead(14)">
                {{ $t('Older than two weeks') }}
            </DropdownMenuItem>
            <DropdownMenuSeparator />
            <DropdownMenuCheckboxItem v-if="canShowRead" v-model="ui.showRead">
                {{ $t('Show read articles') }}
            </DropdownMenuCheckboxItem>
            <DropdownMenuCheckboxItem
                :model-value="ui.order === 'oldest'"
                @update:model-value="
                    (checked: boolean) =>
                        (ui.order = checked ? 'oldest' : 'newest')
                "
            >
                {{ $t('Oldest first') }}
            </DropdownMenuCheckboxItem>
            <DropdownMenuCheckboxItem v-model="ui.importantOnly">
                {{ $t('Only important') }}
            </DropdownMenuCheckboxItem>
            <DropdownMenuCheckboxItem v-model="ui.markReadOnScroll">
                {{ $t('Mark as read when scrolled past') }}
            </DropdownMenuCheckboxItem>
            <DropdownMenuSeparator />
            <DropdownMenuLabel class="text-xs text-muted-foreground">
                {{ $t('Default view') }}
            </DropdownMenuLabel>
            <DropdownMenuRadioGroup v-model="ui.viewMode">
                <DropdownMenuRadioItem value="list">
                    {{ $t('Compact list') }}
                </DropdownMenuRadioItem>
                <DropdownMenuRadioItem value="magazine">
                    {{ $t('Magazine') }}
                </DropdownMenuRadioItem>
                <DropdownMenuRadioItem value="cards">
                    {{ $t('Cards') }}
                </DropdownMenuRadioItem>
            </DropdownMenuRadioGroup>
            <DropdownMenuCheckboxItem v-model="ui.cardsHeadlineOnly">
                {{ $t('Cards: headline only') }}
            </DropdownMenuCheckboxItem>
            <DropdownMenuSeparator />
            <DropdownMenuLabel class="text-xs text-muted-foreground">
                {{ $t('Density') }}
            </DropdownMenuLabel>
            <DropdownMenuRadioGroup v-model="ui.density">
                <DropdownMenuRadioItem value="compact">
                    {{ $t('Compact') }}
                </DropdownMenuRadioItem>
                <DropdownMenuRadioItem value="normal">
                    {{ $t('Normal') }}
                </DropdownMenuRadioItem>
                <DropdownMenuRadioItem value="comfortable">
                    {{ $t('Comfortable') }}
                </DropdownMenuRadioItem>
            </DropdownMenuRadioGroup>
            <template v-if="folder">
                <DropdownMenuSeparator />
                <DropdownMenuLabel class="text-xs text-muted-foreground">
                    {{ $t('Folder') }}
                </DropdownMenuLabel>
                <DropdownMenuCheckboxItem
                    :disabled="!sync.online"
                    :model-value="folder.unread_indicator === 'dot'"
                    @update:model-value="setFolderDot"
                >
                    {{ $t('Hide count') }}
                </DropdownMenuCheckboxItem>
                <ExpiryMenu
                    :value="folder.expire_hours ?? null"
                    :inherited="navigation.defaultExpiry"
                    :disabled="!sync.online"
                    @change="
                        (hours) =>
                            setExpiry(hours, navigation.defaultExpiry, () =>
                                updateFolder(folder!.id, {
                                    expire_hours: hours,
                                }),
                            )
                    "
                />
            </template>
            <template v-if="subscription">
                <DropdownMenuSeparator />
                <DropdownMenuLabel class="text-xs text-muted-foreground">
                    {{ $t('Feed') }}
                </DropdownMenuLabel>
                <DropdownMenuItem :disabled="!sync.online" @select="rename">
                    {{ $t('Rename') }}
                </DropdownMenuItem>
                <DropdownMenuSub>
                    <DropdownMenuSubTrigger :disabled="!sync.online">
                        {{ $t('Move to folder') }}
                    </DropdownMenuSubTrigger>
                    <DropdownMenuSubContent>
                        <DropdownMenuRadioGroup
                            :model-value="String(subscription.folder_id ?? '')"
                            @update:model-value="
                                (value) => moveTo(String(value))
                            "
                        >
                            <DropdownMenuRadioItem value="">
                                {{ $t('No folder') }}
                            </DropdownMenuRadioItem>
                            <DropdownMenuRadioItem
                                v-for="folder in navigation.folders"
                                :key="folder.id"
                                :value="String(folder.id)"
                            >
                                {{ folder.name }}
                            </DropdownMenuRadioItem>
                        </DropdownMenuRadioGroup>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem @select="moveToNewFolder">
                            {{ $t('New folder…') }}
                        </DropdownMenuItem>
                    </DropdownMenuSubContent>
                </DropdownMenuSub>
                <ExpiryMenu
                    :value="subscription.expire_hours ?? null"
                    :inherited="inheritedExpiry"
                    :disabled="!sync.online"
                    @change="
                        (hours) =>
                            setExpiry(hours, inheritedExpiry, () =>
                                updateSubscription(subscription!.id, {
                                    expire_hours: hours,
                                }),
                            )
                    "
                />
                <DropdownMenuItem
                    :disabled="!sync.online"
                    class="text-destructive"
                    @select="remove"
                >
                    {{ $t('Unsubscribe') }}
                </DropdownMenuItem>
            </template>
        </DropdownMenuContent>
    </DropdownMenu>
</template>
