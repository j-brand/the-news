import BootstrapController from '@/actions/App/Http/Controllers/Api/V1/BootstrapController';
import EntryController from '@/actions/App/Http/Controllers/Api/V1/EntryController';
import MutationController from '@/actions/App/Http/Controllers/Api/V1/MutationController';
import { login, logout } from '@/routes';
import type {
    Bootstrap,
    EntryDetail,
    EntryPage,
    ListScope,
    Mutation,
    MutationResult,
} from './types';

export class ApiError extends Error {
    constructor(public readonly status: number) {
        super(`API request failed with status ${status}`);
    }
}

function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]*)/);

    return match ? decodeURIComponent(match[1]) : '';
}

/**
 * Session-authenticated JSON request. An expired session (401) or CSRF token
 * (419) sends the user to the login page; phase 3 replaces this with a banner
 * so the offline outbox survives.
 */
async function request<T>(
    url: string,
    init: { method?: 'GET' | 'POST'; body?: string } = {},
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
        window.location.assign(login.url());
    }

    if (!response.ok) {
        throw new ApiError(response.status);
    }

    return (await response.json()) as T;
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

export function sendMutations(mutations: Mutation[]): Promise<MutationResult> {
    return request(MutationController.url(), {
        method: 'POST',
        body: JSON.stringify({
            client_now: new Date().toISOString(),
            mutations,
        }),
    });
}

/** Ends the session; the caller reloads the page afterwards. */
export async function signOut(): Promise<void> {
    await fetch(logout.url(), {
        method: 'POST',
        credentials: 'same-origin',
        headers: { Accept: 'application/json', 'X-XSRF-TOKEN': xsrfToken() },
    });
}
