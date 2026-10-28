<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { computed, onMounted, ref } from 'vue';
import { toast } from 'vue-sonner';
import {
    currentPushSubscription,
    disablePush,
    enablePush,
    PushPermissionDenied,
    pushSupported,
} from '../lib/push';
import { useNavigationStore } from '../stores/navigation';

/** "Notifications on this device", for rules with a push action. */
const navigation = useNavigationStore();

const supported = ref(false);
const enabled = ref(false);
const busy = ref(false);
const blocked = ref(false);
const publicKey = computed(() => navigation.pushPublicKey);

onMounted(async () => {
    supported.value = pushSupported();

    if (supported.value) {
        blocked.value = Notification.permission === 'denied';
        enabled.value = (await currentPushSubscription()) !== null;
    }
});

async function toggle(): Promise<void> {
    if (!publicKey.value || busy.value) {
        return;
    }

    busy.value = true;

    try {
        if (enabled.value) {
            await disablePush();
            enabled.value = false;
        } else {
            await enablePush(publicKey.value);
            enabled.value = true;
            toast.success(trans('Notifications enabled on this device.'));
        }
    } catch (error) {
        blocked.value = error instanceof PushPermissionDenied;
        toast.error(
            blocked.value
                ? trans('Notifications are blocked in the browser settings.')
                : trans('The change could not be saved.'),
        );
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <label
        v-if="supported && publicKey"
        class="flex cursor-pointer items-center gap-2"
        :class="{ 'opacity-60': blocked }"
    >
        <input
            type="checkbox"
            class="size-3.5 accent-current"
            :checked="enabled"
            :disabled="busy || blocked"
            @change="toggle"
        />
        {{
            blocked
                ? $t('Notifications are blocked in the browser settings.')
                : $t('Notifications on this device')
        }}
    </label>
</template>
