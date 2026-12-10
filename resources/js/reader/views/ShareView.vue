<script setup lang="ts">
import { BookmarkPlus, Menu, Rss } from '@lucide/vue';
import { computed } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { Button } from '@/components/ui/button';
import { sharedLink } from '../lib/share';
import { useEntriesStore } from '../stores/entries';
import { useUiStore } from '../stores/ui';

/** Target of Android's "Share" (manifest share_target): save for later or subscribe. */
const route = useRoute();
const router = useRouter();
const entries = useEntriesStore();
const ui = useUiStore();

const link = computed(() => sharedLink(route.query));

async function saveForLater(): Promise<void> {
    if (
        link.value &&
        (await entries.saveLink(link.value.url, link.value.title))
    ) {
        await router.replace({ name: 'view', params: { view: 'later' } });
    }
}
</script>

<template>
    <div class="flex min-w-0 flex-1 flex-col">
        <header
            class="reader-toolbar flex h-14 shrink-0 items-center gap-1 border-b border-border px-2"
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
            <h1 class="px-2 font-semibold">{{ $t('Shared link') }}</h1>
        </header>

        <div class="mx-auto w-full max-w-lg space-y-4 p-4">
            <template v-if="link">
                <div class="rounded-lg border border-border p-3">
                    <div v-if="link.title" class="font-medium">
                        {{ link.title }}
                    </div>
                    <div class="text-sm break-all text-muted-foreground">
                        {{ link.url }}
                    </div>
                </div>
                <Button class="w-full" @click="saveForLater">
                    <BookmarkPlus />
                    {{ $t('Read later') }}
                </Button>
                <Button
                    class="w-full"
                    variant="outline"
                    @click="ui.openAddFeed(link.url)"
                >
                    <Rss />
                    {{ $t('Subscribe to the site') }}
                </Button>
                <p class="text-xs text-muted-foreground">
                    {{
                        $t(
                            'Saved links appear under “Read later”, offline too once synced.',
                        )
                    }}
                </p>
            </template>
            <p v-else class="text-sm text-muted-foreground">
                {{ $t('No link was shared.') }}
            </p>
        </div>
    </div>
</template>
