import BootstrapController from '@/actions/App/Http/Controllers/Api/V1/BootstrapController';
import EntryController from '@/actions/App/Http/Controllers/Api/V1/EntryController';
import MutationController from '@/actions/App/Http/Controllers/Api/V1/MutationController';
import PushSubscriptionController from '@/actions/App/Http/Controllers/Api/V1/PushSubscriptionController';
import SavedSearchController from '@/actions/App/Http/Controllers/Api/V1/SavedSearchController';
import SearchController from '@/actions/App/Http/Controllers/Api/V1/SearchController';
import SyncController from '@/actions/App/Http/Controllers/Api/V1/SyncController';
import { logout } from '@/routes';
import type {
    Bootstrap,
    EntryDetail,
    EntryPage,
    ListScope,
    Mutation,
    MutationResult,
    SavedSearch,
    SearchPage,
    SyncPage,
} from './types';
import { ApiError } from './errors';

export { ApiError };

let sessionExpiredHandler: () => void = () => {};

/** Called when the session or CSRF token expired (401/419). */
export function onSessionExpired(handler: () => void): void {
    sessionExpiredHandler = handler;
}

export function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]*)/);

    return match ? decodeURIComponent(match[1]) : '';
}

/**
 * Session-authenticated JSON request. An expired session (401) or CSRF token
 * (419) does not redirect: the reader shows a banner and keeps its outbox
 * until the user has signed in again.
 */
async function request<T>(
    url: string,
    init: { method?: 'GET' | 'POST' | 'DELETE'; body?: string } = {},
): Promise<T> {
    const response = await fetch(url, {
        credentials: 'same-origin',
        ...init,
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-XSRF-TOKEN': xsrfToken(),
            ...(init.body ? { 'Content-Type': 'application/json' } : {}),
        },
    });

    if (response.status === 401 || response.status === 419) {
        sessionExpiredHandler();
    }

    if (!response.ok) {
        throw new ApiError(response.status);
    }

    // 201/204 without a body (e.g. push subscriptions).
    const text = await response.text();

    return (text ? JSON.parse(text) : undefined) as T;
}

export function fetchBootstrap(): Promise<Bootstrap> {
    return request(BootstrapController.url());
}

export function fetchEntries(
    scope: ListScope,
    options: { cursor?: string | null; order?: 'newest' | 'oldest' } = {},
): Promise<EntryPage> {
    return request(
        EntryController.index.url({
            query: {
                ...scope,
                order: options.order,
                cursor: options.cursor ?? undefined,
            },
        }),
    );
}

export async function fetchEntry(id: number): Promise<EntryDetail> {
    const response = await request<{ data: EntryDetail }>(
        EntryController.show.url(id),
    );

    return response.data;
}

export async function fetchEntryBatch(ids: number[]): Promise<EntryDetail[]> {
    const response = await request<{ data: EntryDetail[] }>(
        EntryController.batch.url(),
        { method: 'POST', body: JSON.stringify({ ids }) },
    );

    return response.data;
}

/** Loads the full article on demand (throws ApiError 422 when none was found). */
export async function fetchFullText(id: number): Promise<EntryDetail> {
    const response = await request<{ data: EntryDetail }>(
        EntryController.fullText.url(id),
        { method: 'POST' },
    );

    return response.data;
}

export function fetchSearch(query: string, page: number): Promise<SearchPage> {
    return request(SearchController.url({ query: { q: query, page } }));
}

export async function saveSearch(
    name: string,
    query: string,
): Promise<SavedSearch> {
    const response = await request<{ data: SavedSearch }>(
        SavedSearchController.store.url(),
        { method: 'POST', body: JSON.stringify({ name, query }) },
    );

    return response.data;
}

export function fetchSync(
    cursor: string | null,
    page: string | null,
): Promise<SyncPage> {
    return request(
        SyncController.url({
            query: { cursor: cursor ?? undefined, page: page ?? undefined },
        }),
    );
}

export function sendMutations(
    mutations: Mutation[],
    userId?: number,
): Promise<MutationResult> {
    return request(MutationController.url(), {
        method: 'POST',
        body: JSON.stringify({
            client_now: new Date().toISOString(),
            user_id: userId,
            mutations,
        }),
    });
}

/**
 * Ends the session (the response clears site data); the caller reloads the
 * page afterwards. Throws when the server could not be reached.
 */
export async function signOut(): Promise<void> {
    const response = await fetch(logout.url(), {
        method: 'POST',
        credentials: 'same-origin',
        headers: { Accept: 'application/json', 'X-XSRF-TOKEN': xsrfToken() },
    });

    if (!response.ok && response.status !== 401 && response.status !== 419) {
        throw new ApiError(response.status);
    }
}

export function registerPushSubscription(
    subscription: PushSubscriptionJSON,
    deviceLabel: string,
): Promise<void> {
    return request(PushSubscriptionController.store.url(), {
        method: 'POST',
        body: JSON.stringify({
            ...subscription,
            content_encoding: 'aes128gcm',
            device_label: deviceLabel,
        }),
    });
}

export function unregisterPushSubscription(endpoint: string): Promise<void> {
    return request(PushSubscriptionController.destroy.url(), {
        method: 'DELETE',
        body: JSON.stringify({ endpoint }),
    });
}
