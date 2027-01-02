<script setup lang="ts">
import { ArrowLeft, Newspaper, X } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import DigestImage from '../components/DigestImage.vue';
import DigestSources from '../components/DigestSources.vue';
import { formatLong } from '../lib/time';
import { listRouteName } from '../router';
import { useNavigationStore } from '../stores/navigation';
import { useSyncStore } from '../stores/sync';
import { useUiStore } from '../stores/ui';

const route = useRoute();
const router = useRouter();
const navigation = useNavigationStore();
const sync = useSyncStore();
const ui = useUiStore();

const digest = computed(() =>
    navigation.digests.find((d) => d.id === Number(route.params.digestId)),
);
const folderName = computed(() =>
    !digest.value
        ? undefined
        : digest.value.folder_id === null
          ? trans('My feed')
          : navigation.folderName(digest.value.folder_id),
);

/**
 * Opened from a push message, the briefing may be newer than the last sync.
 * One that a newer briefing has replaced leads to that one.
 */
const looking = ref(false);

watch(
    () => route.params.digestId,
    async (id) => {
        if (id === undefined || digest.value) {
            return;
        }

        looking.value = true;
        await sync.refresh();

        if (id !== route.params.digestId) {
            return;
        }

        looking.value = false;
        const folderId =
            route.params.folderId === undefined
                ? null
                : Number(route.params.folderId);
        const newest = navigation.digests.find((d) => d.folder_id === folderId);

        if (!digest.value && newest) {
            void router.replace({
                name: route.name ?? undefined,
                params: { ...route.params, digestId: newest.id },
                query: route.query,
            });
        }
    },
    { immediate: true },
);

function close(): void {
    if (window.history.state?.back) {
        router.back();

        return;
    }

    const { digestId: _digestId, ...params } = route.params;
    void router.replace({
        name: listRouteName(route),
        params,
        query: route.query,
    });
}

function done(): void {
    if (digest.value) {
        ui.dismissDigest(digest.value.id);
    }

    close();
}
</script>

<template>
    <div class="flex h-full min-h-0 flex-col">
        <header
            class="reader-toolbar flex h-14 shrink-0 items-center gap-1 border-b border-border px-2"
        >
            <Button
                variant="ghost"
                size="icon"
                class="lg:hidden"
                :aria-label="$t('Back')"
                @click="close"
            >
                <ArrowLeft />
            </Button>
            <div class="flex-1" />
            <Button v-if="digest" variant="ghost" size="sm" @click="done">
                {{ $t('Done') }}
            </Button>
            <Button
                variant="ghost"
                size="icon"
                class="hidden lg:inline-flex"
                :aria-label="$t('Close')"
                @click="close"
            >
                <X />
            </Button>
        </header>

        <div
            class="reader-article min-h-0 flex-1 overflow-y-auto"
            :data-size="ui.reading.size"
            :data-font="ui.reading.font"
            :data-width="ui.reading.width"
            :data-theme="ui.reading.theme"
        >
            <article
                v-if="digest"
                class="reader-measure mx-auto px-4 py-6 lg:px-8"
            >
                <div
                    class="flex items-center gap-1.5 text-sm text-muted-foreground"
                >
                    <Newspaper class="size-4 text-primary" />
                    {{ $t('Briefing') }}
                    <template v-if="folderName"> · {{ folderName }}</template>
                </div>
                <h1 class="mt-1 text-2xl leading-tight font-bold">
                    {{ formatLong(digest.created_at) }}
                </h1>

                <section
                    v-for="(item, i) in digest.items"
                    :key="`${digest.id}-${i}`"
                    class="mt-8"
                >
                    <DigestImage :urls="item.images ?? []" class="mb-3" />
                    <h2 class="text-lg leading-snug font-semibold">
                        {{ item.headline }}
                    </h2>
                    <p class="mt-2 leading-relaxed">{{ item.text }}</p>
                    <DigestSources :item="item" />
                </section>
            </article>
            <div
                v-else-if="looking"
                class="reader-measure mx-auto space-y-4 px-4 py-6 lg:px-8"
            >
                <Skeleton class="h-8 w-2/3" />
                <Skeleton v-for="n in 4" :key="n" class="h-20 w-full" />
            </div>
            <p
                v-else
                class="px-4 py-12 text-center text-sm text-muted-foreground"
            >
                {{ $t('This briefing is no longer available.') }}
            </p>
        </div>
    </div>
</template>
