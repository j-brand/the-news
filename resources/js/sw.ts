/// <reference lib="webworker" />
import { CacheableResponsePlugin } from 'workbox-cacheable-response';
import { ExpirationPlugin } from 'workbox-expiration';
import { cleanupOutdatedCaches, precacheAndRoute } from 'workbox-precaching';
import { registerRoute } from 'workbox-routing';
import { CacheFirst } from 'workbox-strategies';
import { ApiError } from './reader/api/errors';
import type { Mutation, MutationResult } from './reader/api/types';
import { getMeta } from './reader/db/schema';
import { flushOutbox } from './reader/sync/outbox';

/**
 * Service worker of the reader (served as /sw.js, scope /).
 *
 * - Build assets are precached; the reader shell is network-first with a
 *   cached copy for offline starts.
 * - Proxied images are cache-first (filled by the offline prefetch).
 * - /api, /admin, login and settings are never cached (no route here).
 * - Background sync flushes the outbox when the app is closed.
 * - Push messages (rules with a notification action) are shown; a click
 *   opens the article in an existing window or a new one.
 */
declare const self: ServiceWorkerGlobalScope;

const SHELL_CACHE = 'reader-shell';
/** Every reader route gets the same shell, so one cached copy serves all. */
const SHELL_URL = '/r/unread';
const NETWORK_TIMEOUT_MS = 3000;
/** Route helpers (Wayfinder) are DOM-typed and cannot be used in the worker. */
const MUTATIONS_URL = '/api/v1/mutations';

precacheAndRoute(self.__WB_MANIFEST);
cleanupOutdatedCaches();

self.addEventListener('install', () => void self.skipWaiting());
self.addEventListener('activate', (event) => {
    // A new build references new assets: refresh the shell right away.
    event.waitUntil(Promise.all([self.clients.claim(), refreshShell()]));
});

function isReaderPath(pathname: string): boolean {
    return pathname === '/' || pathname.startsWith('/r/');
}

/** Only a real reader page is kept; a redirect to the login page is not. */
async function storeShell(response: Response): Promise<void> {
    if (
        response.ok &&
        !response.redirected &&
        response.headers.get('Content-Type')?.includes('text/html')
    ) {
        const cache = await caches.open(SHELL_CACHE);
        await cache.put(SHELL_URL, response.clone());
    }
}

async function refreshShell(): Promise<void> {
    try {
        await storeShell(
            await fetch(SHELL_URL, { credentials: 'same-origin' }),
        );
    } catch {
        // Offline while activating; the next navigation stores it.
    }
}

registerRoute(
    ({ request, url }) =>
        request.mode === 'navigate' && isReaderPath(url.pathname),
    async ({ request }) => {
        const network = fetch(request).then(async (response) => {
            await storeShell(response);

            return response;
        });
        const timeout = new Promise<undefined>((resolve) =>
            setTimeout(() => resolve(undefined), NETWORK_TIMEOUT_MS),
        );

        try {
            const response = await Promise.race([network, timeout]);

            if (response) {
                return response;
            }
        } catch {
            // Offline: fall back to the cached shell below.
        }

        const cached = await caches.match(SHELL_URL, {
            cacheName: SHELL_CACHE,
        });

        // Without a cached shell, waiting for the network is all we can do.
        return cached ?? network;
    },
);

registerRoute(
    ({ url }) => url.pathname.startsWith('/img/'),
    new CacheFirst({
        cacheName: 'images',
        plugins: [
            new CacheableResponsePlugin({ statuses: [200] }),
            new ExpirationPlugin({
                maxEntries: 5000,
                maxAgeSeconds: 60 * 24 * 60 * 60,
                purgeOnQuotaError: true,
            }),
        ],
    }),
);

registerRoute(
    ({ url }) =>
        url.pathname.startsWith('/icons/') ||
        url.pathname.startsWith('/favicon') ||
        url.pathname === '/manifest.webmanifest',
    new CacheFirst({
        cacheName: 'static',
        plugins: [new ExpirationPlugin({ maxEntries: 20 })],
    }),
);

type SyncEvent = ExtendableEvent & { tag: string };

self.addEventListener('sync', (event: Event) => {
    const syncEvent = event as SyncEvent;

    if (syncEvent.tag === 'outbox') {
        syncEvent.waitUntil(flushFromWorker());
    }
});

async function flushFromWorker(): Promise<void> {
    const windows = await self.clients.matchAll({ type: 'window' });

    // An open app syncs itself (and updates its counters).
    if (windows.length > 0) {
        windows.forEach((client) => client.postMessage({ type: 'sync' }));

        return;
    }

    await flushOutbox(sendFromWorker);
}

async function sendFromWorker(mutations: Mutation[]): Promise<MutationResult> {
    const response = await fetch(MUTATIONS_URL, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-XSRF-TOKEN': (await getMeta('xsrf')) ?? '',
        },
        body: JSON.stringify({
            client_now: new Date().toISOString(),
            mutations,
        }),
    });

    if (!response.ok) {
        throw new ApiError(response.status);
    }

    return (await response.json()) as MutationResult;
}

type PushPayload = {
    title?: string;
    body?: string;
    icon?: string;
    badge?: string;
    tag?: string;
    data?: { url?: string };
};

self.addEventListener('push', (event: PushEvent) => {
    const payload = (event.data?.json() ?? {}) as PushPayload;

    event.waitUntil(
        self.registration.showNotification(payload.title ?? 'the-news', {
            body: payload.body,
            icon: payload.icon,
            badge: payload.badge,
            tag: payload.tag,
            data: payload.data,
        }),
    );
});

self.addEventListener('notificationclick', (event: NotificationEvent) => {
    event.notification.close();
    const path =
        (event.notification.data as PushPayload['data'])?.url ?? '/r/unread';

    event.waitUntil(
        (async () => {
            const windows = await self.clients.matchAll({
                type: 'window',
                includeUncontrolled: true,
            });
            const open = windows[0];

            if (open) {
                // The app routes in place instead of reloading.
                open.postMessage({ type: 'navigate', path });
                await open.focus();

                return;
            }

            await self.clients.openWindow(path);
        })(),
    );
});
