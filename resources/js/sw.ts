/// <reference lib="webworker" />
import { CacheableResponsePlugin } from 'workbox-cacheable-response';
import { ExpirationPlugin } from 'workbox-expiration';
import { cleanupOutdatedCaches, precacheAndRoute } from 'workbox-precaching';
import { registerRoute } from 'workbox-routing';
import { CacheFirst } from 'workbox-strategies';
import { ApiError } from './reader/api/errors';
import type { Mutation, MutationResult } from './reader/api/types';
import { getMeta } from './reader/db/schema';
import { flushOutbox, holdsExpired } from './reader/sync/outbox';

/**
 * Service worker of the reader (served as /sw.js, scope /).
 *
 * - Build assets are precached; the reader shell is network-first with a
 *   cached copy for offline starts.
 * - Proxied images are cache-first (filled by the offline prefetch).
 * - /api, /admin, login and settings are never cached (no route here).
 * - Background sync flushes the outbox when the app is closed.
 * - Push messages (rules with a notification action, a new briefing) are
 *   shown; a click opens the article or briefing in an existing window or a
 *   new one.
 */
declare const self: ServiceWorkerGlobalScope;

const SHELL_CACHE = 'reader-shell';
/**
 * Icons and the web manifest, cache-first. Bump the version when they change
 * (new logo, start URL), otherwise installed clients keep serving the old
 * files.
 */
const STATIC_CACHE = 'static-v3';
const OUTDATED_STATIC_CACHES = ['static', 'static-v2'];
/** Every reader route gets the same shell, so one cached copy serves all. */
const SHELL_URL = '/r/unread';
const NETWORK_TIMEOUT_MS = 3000;
const SEND_TIMEOUT_MS = 30_000;
/** Route helpers (Wayfinder) are DOM-typed and cannot be used in the worker. */
const MUTATIONS_URL = '/api/v1/mutations';

precacheAndRoute(self.__WB_MANIFEST);
cleanupOutdatedCaches();

self.addEventListener('install', () => void self.skipWaiting());
self.addEventListener('activate', (event) => {
    // A new build references new assets: refresh the shell right away.
    event.waitUntil(
        Promise.all([
            self.clients.claim(),
            refreshShell(),
            ...OUTDATED_STATIC_CACHES.map((name) => caches.delete(name)),
        ]),
    );
});

function isReaderPath(pathname: string): boolean {
    return pathname === '/' || pathname.startsWith('/r/');
}

/** Only a real reader page counts; a redirect to the login page does not. */
function isShell(response: Response): boolean {
    return (
        response.ok &&
        !response.redirected &&
        !!response.headers.get('Content-Type')?.includes('text/html')
    );
}

async function storeShell(response: Response): Promise<void> {
    if (isShell(response)) {
        const cache = await caches.open(SHELL_CACHE);
        await cache.put(SHELL_URL, response.clone());
    }
}

/**
 * The shell of the previous build references hashed assets that are no
 * longer precached; keeping it would start the app offline into a blank
 * page, so it is replaced or dropped.
 */
async function refreshShell(): Promise<void> {
    try {
        const response = await fetch(SHELL_URL, { credentials: 'same-origin' });

        if (isShell(response)) {
            await storeShell(response);

            return;
        }
    } catch {
        // Offline while activating.
    }

    await caches.delete(SHELL_CACHE);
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

            // A server error page is worse than the cached shell.
            if (response && response.status < 500) {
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
        cacheName: STATIC_CACHE,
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
    // The app may have been closed while "Undo" was still on offer.
    await holdsExpired();

    const windows = await self.clients.matchAll({ type: 'window' });
    const visible = windows.filter(
        (client) => client.visibilityState === 'visible',
    );

    // A visible app syncs itself (and updates its counters). A frozen
    // background tab would not, so the worker flushes; the server ignores
    // mutations it already applied.
    if (visible.length > 0) {
        visible.forEach((client) => client.postMessage({ type: 'sync' }));

        return;
    }

    await flushOutbox(sendFromWorker);
}

async function sendFromWorker(
    mutations: Mutation[],
    userId: number | undefined,
): Promise<MutationResult> {
    const response = await fetch(MUTATIONS_URL, {
        method: 'POST',
        credentials: 'same-origin',
        signal: AbortSignal.timeout(SEND_TIMEOUT_MS),
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-XSRF-TOKEN': (await getMeta('xsrf')) ?? '',
        },
        body: JSON.stringify({
            client_now: new Date().toISOString(),
            user_id: userId,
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
    /** Alert again although a notification with the same tag is still shown. */
    renotify?: boolean;
    data?: { url?: string };
};

self.addEventListener('push', (event: PushEvent) => {
    const payload = (event.data?.json() ?? {}) as PushPayload;

    event.waitUntil(
        self.registration.showNotification(payload.title ?? 'The News', {
            body: payload.body,
            icon: payload.icon,
            badge: payload.badge,
            tag: payload.tag,
            renotify: payload.renotify ?? false,
            data: payload.data,
            // renotify is missing in TypeScript's DOM types.
        } as NotificationOptions),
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
            const reader = windows.find((client) =>
                isReaderPath(new URL(client.url).pathname),
            );

            if (reader) {
                // The reader routes in place instead of reloading.
                reader.postMessage({ type: 'navigate', path });
                await reader.focus();

                return;
            }

            // Admin or settings tab: take it over, else open a new window.
            const other = windows[0];

            if (other) {
                await (await other.navigate(path))?.focus();

                return;
            }

            await self.clients.openWindow(path);
        })(),
    );
});
