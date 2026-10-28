/**
 * Service worker registration (production builds only; the dev server has no
 * built worker) and background sync for the outbox.
 */

type SyncManager = { register(tag: string): Promise<void> };

export function registerServiceWorker(handlers: {
    onSyncRequest: () => void;
    onNavigate: (path: string) => void;
}): void {
    if (!('serviceWorker' in navigator) || !import.meta.env.PROD) {
        return;
    }

    void navigator.serviceWorker
        .register('/sw.js', { scope: '/' })
        .catch((error: unknown) => console.warn('Service worker', error));

    navigator.serviceWorker.addEventListener('message', (event) => {
        const message = event.data as { type?: string; path?: string } | null;

        // Background sync fired while the app is open: let the app do it.
        if (message?.type === 'sync') {
            handlers.onSyncRequest();
        }

        // A notification was clicked.
        if (message?.type === 'navigate' && message.path?.startsWith('/')) {
            handlers.onNavigate(message.path);
        }
    });
}

/** Ask the browser to flush the outbox once it is online again. */
export async function requestBackgroundSync(): Promise<void> {
    if (!('serviceWorker' in navigator)) {
        return;
    }

    const registration = (await navigator.serviceWorker.getRegistration()) as
        | (ServiceWorkerRegistration & { sync?: SyncManager })
        | undefined;

    await registration?.sync?.register('outbox').catch(() => {});
}

export function isServiceWorkerActive(): boolean {
    return !!navigator.serviceWorker?.controller;
}
