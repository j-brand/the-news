import BootstrapController from '@/actions/App/Http/Controllers/Api/V1/BootstrapController';
import CinemaController from '@/actions/App/Http/Controllers/Api/V1/CinemaController';
import EntryController from '@/actions/App/Http/Controllers/Api/V1/EntryController';
import MutationController from '@/actions/App/Http/Controllers/Api/V1/MutationController';
import FolderController from '@/actions/App/Http/Controllers/Api/V1/FolderController';
import PushSubscriptionController from '@/actions/App/Http/Controllers/Api/V1/PushSubscriptionController';
import SubscriptionController from '@/actions/App/Http/Controllers/Api/V1/SubscriptionController';
import SavedSearchController from '@/actions/App/Http/Controllers/Api/V1/SavedSearchController';
import SearchController from '@/actions/App/Http/Controllers/Api/V1/SearchController';
import SyncController from '@/actions/App/Http/Controllers/Api/V1/SyncController';
import { logout } from '@/routes';
import type {
    Bootstrap,
    CinemaSnapshot,
    DuplicateLink,
    EntryDetail,
    EntryPage,
    FeedCandidate,
    Folder,
    ListScope,
    Mutation,
    MutationResult,
    SavedSearch,
    SearchFilters,
    SearchPage,
    Subscription,
    SyncPage,
    UnreadIndicator,
} from './types';
import { ApiError } from './errors';

export { ApiError };

/**
 * A connection that died without an error (switching between Wi-Fi and
 * mobile) would otherwise keep the sync waiting for good, and with it every
 * later change. Covers the download, too.
 */
const TIMEOUT_MS = 30_000;
/** Large downloads on slow connections, or the server loads pages itself. */
const LONG_TIMEOUT_MS = 90_000;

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
    {
        timeoutMs = TIMEOUT_MS,
        ...init
    }: {
        method?: 'GET' | 'POST' | 'PATCH' | 'DELETE';
        body?: string;
        timeoutMs?: number;
    } = {},
): Promise<T> {
    const response = await fetch(url, {
        credentials: 'same-origin',
        signal: AbortSignal.timeout(timeoutMs),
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
        throw new ApiError(response.status, await errorMessage(response));
    }

    // 201/204 without a body (e.g. push subscriptions).
    const text = await response.text();

    return (text ? JSON.parse(text) : undefined) as T;
}

async function errorMessage(response: Response): Promise<string | null> {
    try {
        const body = (await response.json()) as { message?: unknown };

        return typeof body.message === 'string' && body.message !== ''
            ? body.message
            : null;
    } catch {
        return null;
    }
}

export function fetchBootstrap(): Promise<Bootstrap> {
    return request(BootstrapController.url());
}

/** Releases, programme and the user's list, all at once. */
export function fetchCinema(): Promise<CinemaSnapshot> {
    return request(CinemaController.url());
}

export function fetchEntries(
    scope: ListScope,
    options: {
        cursor?: string | null;
        order?: 'newest' | 'oldest';
        minRelevance?: number;
        timeoutMs?: number;
    } = {},
): Promise<EntryPage> {
    return request(
        EntryController.index.url({
            query: {
                ...scope,
                order: options.order,
                cursor: options.cursor ?? undefined,
                min_relevance: options.minRelevance,
            },
        }),
        { timeoutMs: options.timeoutMs },
    );
}

export async function fetchEntry(id: number): Promise<EntryDetail> {
    const response = await request<{ data: EntryDetail }>(
        EntryController.show.url(id),
    );

    return response.data;
}

/** Articles with the same news that were set aside as duplicates (online only). */
export async function fetchDuplicates(id: number): Promise<DuplicateLink[]> {
    const response = await request<{ data: DuplicateLink[] }>(
        EntryController.duplicates.url(id),
    );

    return response.data;
}

export async function fetchEntryBatch(ids: number[]): Promise<EntryDetail[]> {
    const response = await request<{ data: EntryDetail[] }>(
        EntryController.batch.url(),
        {
            method: 'POST',
            body: JSON.stringify({ ids }),
            timeoutMs: LONG_TIMEOUT_MS,
        },
    );

    return response.data;
}

/** Loads the full article on demand (throws ApiError 422 when none was found). */
export async function fetchFullText(id: number): Promise<EntryDetail> {
    const response = await request<{ data: EntryDetail }>(
        EntryController.fullText.url(id),
        { method: 'POST', timeoutMs: LONG_TIMEOUT_MS },
    );

    return response.data;
}

export function fetchSearch(
    query: string,
    page: number,
    filters: SearchFilters = {},
): Promise<SearchPage> {
    return request(
        SearchController.url({ query: { q: query, page, ...filters } }),
    );
}

export async function saveSearch(
    name: string,
    query: string,
    filters: SearchFilters = {},
): Promise<SavedSearch> {
    const response = await request<{ data: SavedSearch }>(
        SavedSearchController.store.url(),
        { method: 'POST', body: JSON.stringify({ name, query, ...filters }) },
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
        { timeoutMs: LONG_TIMEOUT_MS },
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

/**
 * Feed candidates for a website, feed URL, YouTube channel, Mastodon or
 * Bluesky account, or feed search results for a search term (`search` tells
 * which, for the empty-result message).
 */
export async function discoverFeeds(
    input: string,
): Promise<{ candidates: FeedCandidate[]; search: boolean }> {
    const response = await request<{
        data: FeedCandidate[];
        meta: { search: boolean };
    }>(SubscriptionController.discover.url(), {
        method: 'POST',
        body: JSON.stringify({ input }),
        timeoutMs: LONG_TIMEOUT_MS,
    });

    return { candidates: response.data, search: response.meta.search };
}

export async function subscribe(
    candidate: FeedCandidate,
    options: { folderId?: number | null; title?: string },
): Promise<Subscription> {
    const response = await request<{ data: Subscription }>(
        SubscriptionController.store.url(),
        {
            method: 'POST',
            timeoutMs: LONG_TIMEOUT_MS,
            body: JSON.stringify({
                candidate: candidate.token,
                folder_id: options.folderId ?? null,
                title: options.title || null,
            }),
        },
    );

    return response.data;
}

export async function updateSubscription(
    id: number,
    changes: {
        title_override?: string | null;
        folder_id?: number | null;
        expire_hours?: number | null;
    },
): Promise<Subscription> {
    const response = await request<{ data: Subscription }>(
        SubscriptionController.update.url(id),
        { method: 'PATCH', body: JSON.stringify(changes) },
    );

    return response.data;
}

export function unsubscribe(id: number): Promise<void> {
    return request(SubscriptionController.destroy.url(id), {
        method: 'DELETE',
    });
}

export async function updateFolder(
    id: number,
    changes: {
        unread_indicator?: UnreadIndicator;
        expire_hours?: number | null;
    },
): Promise<Folder> {
    const response = await request<{ data: Folder }>(
        FolderController.update.url(id),
        { method: 'PATCH', body: JSON.stringify(changes) },
    );

    return response.data;
}

export async function createFolder(name: string): Promise<Folder> {
    const response = await request<{ data: Folder }>(
        FolderController.store.url(),
        {
            method: 'POST',
            body: JSON.stringify({ name }),
        },
    );

    return response.data;
}
