<script setup lang="ts">
import { CloudOff, RefreshCw } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import { formatRelative } from '../lib/time';
import { useSyncStore } from '../stores/sync';
import { useUiStore } from '../stores/ui';
import PushToggle from './PushToggle.vue';

const sync = useSyncStore();
const ui = useUiStore();

const megabytes = computed(() =>
    sync.storage ? Math.round(sync.storage.usage / (1024 * 1024)) : null,
);

const status = computed(() => {
    if (!sync.online) {
        return trans('Offline');
    }

    if (sync.running) {
        return trans('Syncing…');
    }

    if (sync.failed) {
        return trans('Sync failed');
    }

    return sync.lastSyncAt
        ? trans('Synced :time', { time: formatRelative(sync.lastSyncAt) })
        : trans('Not synced yet');
});
</script>

<template>
    <div class="space-y-1 px-3 py-2 text-xs text-muted-foreground">
        <div class="flex items-center gap-2">
            <CloudOff v-if="!sync.online" class="size-3.5" />
            <span class="flex-1">{{ status }}</span>
            <button
                type="button"
                class="rounded p-1 hover:bg-sidebar-accent disabled:opacity-50"
                :disabled="!sync.online || sync.running"
                :aria-label="$t('Sync now')"
                @click="sync.sync()"
            >
                <RefreshCw
                    class="size-3.5"
                    :class="{ 'animate-spin': sync.running }"
                />
            </button>
        </div>
        <div v-if="sync.pending">
            {{
                $tChoice(':count changes pending', sync.pending, {
                    count: String(sync.pending),
                })
            }}
        </div>
        <div>
            {{
                $t(':count articles offline', {
                    count: sync.storedEntries.toLocaleString('de-DE'),
                })
            }}<template v-if="megabytes !== null">
                · {{ megabytes }} MB</template
            >
            <template v-if="sync.storage && !sync.storage.persisted">
                · {{ $t('storage may be cleared') }}
            </template>
        </div>
        <label class="flex cursor-pointer items-center gap-2 pt-1">
            <input
                v-model="ui.imagesOnWifiOnly"
                type="checkbox"
                class="size-3.5 accent-current"
            />
            {{ $t('Load images for offline reading only on Wi-Fi') }}
        </label>
        <PushToggle />
    </div>
</template>
