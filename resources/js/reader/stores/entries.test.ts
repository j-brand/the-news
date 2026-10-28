import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import type { Bootstrap } from '../api/types';
import { db, setMeta } from '../db/schema';
import { completeLocally, useEntriesStore } from './entries';
import { useNavigationStore } from './navigation';

vi.mock('../api/client', () => ({
    fetchEntries: vi.fn(async () => ({
        data: [],
        next_cursor: null,
        high_water_mark: 0,
    })),
    fetchSearch: vi.fn(),
    fetchBootstrap: vi.fn(),
    sendMutations: vi.fn(async () => ({
        applied: [],
        skipped: [],
        counts: { unread: {}, saved_searches: {}, starred: 0, read_later: 0 },
    })),
    fetchSync: vi.fn(),
    fetchEntryBatch: vi.fn(),
    onSessionExpired: vi.fn(),
    xsrfToken: () => '',
    ApiError: class extends Error {},
}));

const bootstrap: Bootstrap = {
    user: { id: 1, name: 'Anna', timezone: 'Europe/Berlin', settings: {} },
    folders: [],
    saved_searches: [],
    tags: [{ id: 3, name: 'Archiv', color: null }],
    subscriptions: [
        {
            id: 1,
            feed_id: 1,
            folder_id: null,
            title: 'Feed',
            site_url: null,
            icon_url: null,
            position: 0,
            view_mode: null,
            health: 'ok',
        },
    ],
    counts: {
        unread: { 1: 2 },
        saved_searches: {},
        tags: {},
        starred: 0,
        read_later: 0,
    },
    push: { public_key: null },
    offline: {
        unread_limit: 2000,
        saved_limit: 1000,
        read_days: 7,
        tombstone_days: 30,
    },
    server_time: '2026-10-28T12:00:00.000Z',
};

beforeEach(async () => {
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
    setActivePinia(createPinia());
    await Promise.all([db.entries.clear(), db.outbox.clear(), db.meta.clear()]);
    await setMeta('userId', 1);
    await useNavigationStore().applyBootstrap(structuredClone(bootstrap));
});

describe('markAllRead', () => {
    it('queues the mutation with the current list scope', async () => {
        const entries = useEntriesStore();
        await entries.open({ view: 'unread', feed_id: 1 });

        await entries.markAllRead();

        const [item] = await db.outbox.toArray();
        expect(item.mutation).toMatchObject({
            type: 'entries.mark_read',
            scope: { view: 'unread', feed_id: 1 },
        });
        expect(useNavigationStore().unreadForFeed(1)).toBe(0);
    });
});

describe('tags', () => {
    it('can create a tag on the device and persist the navigation data', async () => {
        const navigation = useNavigationStore();

        const id = navigation.ensureTag('Neu');

        expect(id).toBeLessThan(0);
        await expect(
            navigation.applyCounts(structuredClone(bootstrap.counts)),
        ).resolves.toBeUndefined();
    });
});

describe('completeLocally', () => {
    it.each([
        [{ view: 'unread' }, true],
        [{ view: 'starred' }, true],
        [{ view: 'later', feed_id: 2 }, true],
        [{ view: 'all' }, false],
        [{ view: 'all', feed_id: 2 }, false],
        [{ view: 'all', tag_id: 3 }, false],
    ] as const)('%o → %s', (scope, expected) => {
        expect(completeLocally(scope)).toBe(expected);
    });
});
