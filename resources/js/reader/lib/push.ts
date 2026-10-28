import {
    registerPushSubscription,
    unregisterPushSubscription,
} from '../api/client';
import { isServiceWorkerActive } from './pwa';

/**
 * Web Push on this device: subscribe with the server's VAPID key and
 * register the subscription, or remove it again.
 */

export class PushPermissionDenied extends Error {}

export function pushSupported(): boolean {
    return (
        'PushManager' in window &&
        'Notification' in window &&
        isServiceWorkerActive()
    );
}

export async function currentPushSubscription(): Promise<PushSubscription | null> {
    const registration = await navigator.serviceWorker.ready;

    return registration.pushManager.getSubscription();
}

export async function enablePush(publicKey: string): Promise<void> {
    if ((await Notification.requestPermission()) !== 'granted') {
        throw new PushPermissionDenied();
    }

    const registration = await navigator.serviceWorker.ready;
    const subscription = await registration.pushManager.subscribe({
        userVisibleOnly: true,
        applicationServerKey: base64UrlToBytes(publicKey),
    });

    await registerPushSubscription(subscription.toJSON(), deviceLabel());
}

export async function disablePush(): Promise<void> {
    const subscription = await currentPushSubscription();

    if (subscription) {
        await unregisterPushSubscription(subscription.endpoint);
        await subscription.unsubscribe();
    }
}

/** "Android · Chrome", shown in the device list of the settings. */
function deviceLabel(): string {
    const ua = navigator.userAgent;
    const platform =
        [/Android/, /iPhone|iPad/, /Windows/, /Mac OS/, /Linux/]
            .map((pattern) => ua.match(pattern)?.[0])
            .find(Boolean) ?? '';
    const browser =
        [/Edg\//, /Firefox\//, /Chrome\//, /Safari\//]
            .map((pattern) => ua.match(pattern)?.[0].replace('/', ''))
            .find(Boolean) ?? '';

    return [platform.replace('Mac OS', 'macOS'), browser.replace('Edg', 'Edge')]
        .filter(Boolean)
        .join(' · ');
}

function base64UrlToBytes(value: string): Uint8Array<ArrayBuffer> {
    const base64 = (value + '='.repeat((4 - (value.length % 4)) % 4))
        .replace(/-/g, '+')
        .replace(/_/g, '/');
    const raw = atob(base64);
    const bytes = new Uint8Array(new ArrayBuffer(raw.length));

    for (let i = 0; i < raw.length; i++) {
        bytes[i] = raw.charCodeAt(i);
    }

    return bytes;
}
