<script setup lang="ts">
import { LoaderCircle } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { toast } from 'vue-sonner';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { createFolder, discoverFeeds, subscribe } from '../api/client';
import type { FeedCandidate } from '../api/types';
import { useNavigationStore } from '../stores/navigation';
import { useSyncStore } from '../stores/sync';
import { useUiStore } from '../stores/ui';

/**
 * Add a feed from the reader: address → candidates (YouTube, Mastodon, …)
 * → folder and title. Online only.
 */
const ui = useUiStore();
const navigation = useNavigationStore();
const sync = useSyncStore();
const router = useRouter();

const NEW_FOLDER = 'new';

const input = ref('');
const candidates = ref<FeedCandidate[] | null>(null);
const chosen = ref(0);
const folder = ref<string>('');
const newFolderName = ref('');
const title = ref('');
const busy = ref(false);
const error = ref<string | null>(null);

const open = computed({
    get: () => ui.addFeed.open,
    set: (value: boolean) => (ui.addFeed.open = value),
});

watch(
    () => ui.addFeed.open,
    (isOpen) => {
        if (isOpen) {
            input.value = ui.addFeed.input;
            candidates.value = null;
            chosen.value = 0;
            folder.value = '';
            newFolderName.value = '';
            title.value = '';
            error.value = null;

            if (input.value) {
                void search();
            }
        }
    },
);

async function search(): Promise<void> {
    if (!input.value.trim() || busy.value) {
        return;
    }

    busy.value = true;
    error.value = null;

    try {
        candidates.value = await discoverFeeds(input.value.trim());
        chosen.value = 0;

        if (candidates.value.length === 0) {
            error.value = trans(
                'No feed found. Try the address of the feed itself.',
            );
        }
    } catch {
        candidates.value = null;
        error.value = trans('The address could not be loaded.');
    } finally {
        busy.value = false;
    }
}

async function add(): Promise<void> {
    const candidate = candidates.value?.[chosen.value];

    if (!candidate || busy.value) {
        return;
    }

    busy.value = true;

    try {
        let folderId: number | null = folder.value
            ? Number(folder.value)
            : null;

        if (folder.value === NEW_FOLDER) {
            folderId = newFolderName.value.trim()
                ? (await createFolder(newFolderName.value.trim())).id
                : null;
        }

        const subscription = await subscribe(candidate, {
            folderId,
            title: title.value.trim(),
        });
        toast.success(trans('Feed added.'));
        open.value = false;
        await sync.sync();
        await router.push({
            name: 'feed',
            params: { feedId: subscription.feed_id },
        });
    } catch {
        toast.error(trans('The change could not be saved.'));
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="max-w-lg">
            <DialogHeader>
                <DialogTitle>{{ $t('Add feed') }}</DialogTitle>
                <DialogDescription>
                    {{
                        $t(
                            'Also YouTube channels, Mastodon accounts (@name@instance) and Bluesky profiles.',
                        )
                    }}
                </DialogDescription>
            </DialogHeader>

            <p v-if="!sync.online" class="text-sm text-muted-foreground">
                {{ $t('Adding feeds needs a connection.') }}
            </p>

            <template v-else>
                <form class="flex gap-2" @submit.prevent="search">
                    <input
                        v-model="input"
                        type="text"
                        inputmode="url"
                        autocapitalize="off"
                        class="h-9 min-w-0 flex-1 rounded-md border border-input bg-transparent px-3 text-sm outline-none focus-visible:ring-2 focus-visible:ring-ring/50"
                        :placeholder="$t('Website or feed address')"
                        :aria-label="$t('Website or feed address')"
                    />
                    <Button type="submit" variant="outline" :disabled="busy">
                        <LoaderCircle
                            v-if="busy && !candidates"
                            class="animate-spin"
                        />
                        {{ $t('Search') }}
                    </Button>
                </form>

                <p v-if="error" class="text-sm text-destructive">{{ error }}</p>

                <form
                    v-if="candidates && candidates.length > 0"
                    class="space-y-4"
                    @submit.prevent="add"
                >
                    <fieldset class="space-y-2">
                        <legend class="mb-1 text-sm font-medium">
                            {{ $t('Feed') }}
                        </legend>
                        <label
                            v-for="(candidate, index) in candidates"
                            :key="candidate.token"
                            class="flex cursor-pointer items-start gap-2 rounded-md border border-border p-2 text-sm"
                        >
                            <input
                                v-model="chosen"
                                type="radio"
                                name="candidate"
                                :value="index"
                                class="mt-1"
                            />
                            <span class="min-w-0">
                                <span class="block font-medium">
                                    {{ candidate.title ?? candidate.url }}
                                </span>
                                <span
                                    class="block truncate text-xs text-muted-foreground"
                                >
                                    {{ candidate.url }}
                                </span>
                            </span>
                        </label>
                    </fieldset>

                    <label class="block space-y-1 text-sm">
                        <span class="font-medium">{{ $t('Folder') }}</span>
                        <select
                            v-model="folder"
                            class="h-9 w-full rounded-md border border-input bg-transparent px-2"
                        >
                            <option value="">{{ $t('No folder') }}</option>
                            <option
                                v-for="item in navigation.folders"
                                :key="item.id"
                                :value="String(item.id)"
                            >
                                {{ item.name }}
                            </option>
                            <option :value="NEW_FOLDER">
                                {{ $t('New folder…') }}
                            </option>
                        </select>
                    </label>
                    <input
                        v-if="folder === NEW_FOLDER"
                        v-model="newFolderName"
                        type="text"
                        maxlength="100"
                        class="h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm"
                        :placeholder="$t('Name of the new folder')"
                        :aria-label="$t('Name of the new folder')"
                    />

                    <label class="block space-y-1 text-sm">
                        <span class="font-medium">{{
                            $t('Custom title')
                        }}</span>
                        <input
                            v-model="title"
                            type="text"
                            maxlength="250"
                            class="h-9 w-full rounded-md border border-input bg-transparent px-3"
                        />
                    </label>

                    <div class="flex justify-end">
                        <Button type="submit" :disabled="busy">
                            <LoaderCircle v-if="busy" class="animate-spin" />
                            {{ $t('Add feed') }}
                        </Button>
                    </div>
                </form>
            </template>
        </DialogContent>
    </Dialog>
</template>
