import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { toast } from 'vue-sonner';
import { fetchEntryBatch, fetchSync, sendMutations } from '../api/client';
import type { Bootstrap } from '../api/types';
import { db, setMeta } from '../db/schema';
import type { StoredEntry } from '../db/schema';
import { completeLocally, useEntriesStore } from './entries';
import { useNavigationStore } from './navigation';
import { useSyncStore } from './sync';
import { useUiStore } from './ui';

vi.mock('vue-sonner', () => ({
    toast: Object.assign(vi.fn(), {
        success: vi.fn(),
        error: vi.fn(),
        dismiss: vi.fn(),
    }),
}));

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

function stored(
    id: number,
    hour: number,
    overrides: Partial<StoredEntry> = {},
): StoredEntry {
    return {
        id,
        feed_id: 1,
        feed_title: 'Feed',
        title: `Eintrag ${id}`,
        url: null,
        author: null,
        summary: null,
        thumbnail_url: null,
        content_html: null,
        has_full_text: false,
        published_at: `2026-10-28T${String(hour).padStart(2, '0')}:00:00Z`,
        is_read: false,
        is_starred: false,
        is_read_later: false,
        read_changed_at: null,
        content_rev: 0,
        tag_ids: [],
        saved_search_ids: [],
        has_content: true,
        images_cached: false,
        story_id: null,
        relevance: null,
        topic: null,
        ai_summary: null,
        ...overrides,
    };
}

describe('Claude ratings', () => {
    beforeEach(async () => {
        await db.entries.bulkPut([
            stored(1, 11, { story_id: 7, relevance: 3 }),
            stored(2, 10, { relevance: 0 }),
            stored(3, 9, { story_id: 7, relevance: 2 }),
        ]);
    });

    it('hides articles rated below important when asked', async () => {
        useUiStore().importantOnly = true;
        const entries = useEntriesStore();
        await entries.open({ view: 'unread', feed_id: 1 });

        expect(entries.entries.map((e) => e.id)).toEqual([1, 3]);
    });

    it('takes over a rating that arrives later', async () => {
        await db.entries.update(2, { relevance: null, ai_summary: null });
        const entries = useEntriesStore();
        await entries.open({ view: 'unread', feed_id: 1 });

        await db.entries.update(2, { relevance: 3, ai_summary: 'Kurz.' });
        await entries.refreshAfterSync();

        expect(entries.find(2)).toMatchObject({
            relevance: 3,
            ai_summary: 'Kurz.',
        });
    });
});

describe('verdicts for Claude', () => {
    beforeEach(async () => {
        await db.entries.put(stored(1, 11, { relevance: 2 }));
    });

    it('stores the verdict on the device and queues it for the server', async () => {
        const entries = useEntriesStore();
        await entries.open({ view: 'unread', feed_id: 1 });
        const entry = entries.find(1)!;

        await entries.toggleFeedback(entry, -1);

        expect(entry.feedback).toBe(-1);
        expect((await db.entries.get(1))?.feedback).toBe(-1);
        const [item] = await db.outbox.toArray();
        expect(item.mutation).toMatchObject({
            type: 'entry.feedback',
            entry_id: 1,
            feedback: -1,
        });
    });

    it('takes the verdict back when it is given again', async () => {
        const entries = useEntriesStore();
        await entries.open({ view: 'unread', feed_id: 1 });
        const entry = entries.find(1)!;

        await entries.toggleFeedback(entry, 1);
        await entries.toggleFeedback(entry, 1);

        expect(entry.feedback).toBeNull();
        expect((await db.entries.get(1))?.feedback).toBeNull();
        const queued = (await db.outbox.toArray()).map((item) => item.mutation);
        expect(queued).toMatchObject([{ feedback: 1 }, { feedback: null }]);
    });
});

/** Presses "Undo" on the latest message. */
async function pressUndo(done: () => Promise<boolean>): Promise<void> {
    const [, options] = vi.mocked(toast).mock.lastCall as unknown as [
        string,
        { action: { onClick: () => void } },
    ];
    options.action.onClick();
    await vi.waitFor(async () => expect(await done()).toBe(true));
}

describe('undoing "mark all as read"', () => {
    beforeEach(async () => {
        await setMeta('highWaterMark', 50);
        await db.entries.bulkPut([
            stored(1, 11),
            stored(2, 10, { read_changed_at: '2026-10-28T10:30:00.000Z' }),
            stored(3, 9, {
                is_read: true,
                read_changed_at: '2026-10-28T09:30:00.000Z',
            }),
        ]);
    });

    it('restores the articles, the list and the counters and sends nothing', async () => {
        const entries = useEntriesStore();
        await entries.open({ view: 'unread', feed_id: 1 });
        const before = await db.entries.toArray();

        await entries.markAllRead();
        expect(entries.entries.every((e) => e.is_read)).toBe(true);
        expect((await db.entries.get(1))?.is_read).toBe(true);
        await pressUndo(async () => (await db.outbox.count()) === 0);
        await vi.waitFor(() =>
            expect(useNavigationStore().unreadForFeed(1)).toBe(2),
        );

        expect(await db.entries.toArray()).toEqual(before);
        expect(entries.entries.map((e) => e.is_read)).toEqual([false, false]);
    });

    it('keeps what the user changed after it', async () => {
        const entries = useEntriesStore();
        await entries.open({ view: 'unread', feed_id: 1 });
        vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'Date'] });
        await entries.markAllRead();
        // Their own decision, a moment later: unread and read again.
        const first = entries.find(1)!;
        vi.advanceTimersByTime(1000);
        await entries.setFlag(first, 'read', false);
        await entries.setFlag(first, 'read', true);

        await pressUndo(async () => !(await db.entries.get(2))?.is_read);

        expect((await db.entries.get(1))?.is_read).toBe(true);
        expect(await db.outbox.count()).toBe(2);
        await vi.waitFor(() =>
            expect(useNavigationStore().unreadForFeed(1)).toBe(1),
        );
    });

    it('works after a double tap', async () => {
        const entries = useEntriesStore();
        await entries.open({ view: 'unread', feed_id: 1 });

        await Promise.all([entries.markAllRead(), entries.markAllRead()]);
        await entries.markAllRead();
        await pressUndo(async () => (await db.outbox.count()) === 0);

        expect((await db.entries.get(1))?.is_read).toBe(false);
        expect((await db.entries.get(2))?.is_read).toBe(false);
    });

    it('refills a list opened in the meantime', async () => {
        const entries = useEntriesStore();
        await entries.open({ view: 'unread', feed_id: 1 });
        await entries.markAllRead();
        await entries.open({ view: 'unread' });
        expect(entries.entries).toEqual([]);

        await pressUndo(async () => entries.entries.length === 2);
    });

    it('leaves the counters right when an older send finishes in between', async () => {
        let respond = () => {};
        vi.mocked(sendMutations).mockImplementationOnce(
            (mutations) =>
                new Promise((resolve) => {
                    respond = () =>
                        resolve({
                            applied: mutations.map((m) => m.id),
                            skipped: [],
                            counts: {
                                unread: { 1: 2 },
                                saved_searches: {},
                                starred: 1,
                                read_later: 0,
                            },
                        });
                }),
        );
        const entries = useEntriesStore();
        const navigation = useNavigationStore();
        await entries.open({ view: 'unread', feed_id: 1 });
        await entries.setFlag(entries.find(1)!, 'starred', true);
        const flushed = useSyncStore().flushNow();
        await vi.waitFor(() => expect(sendMutations).toHaveBeenCalled());

        await entries.markAllRead();
        respond();
        await flushed;
        expect(navigation.unreadForFeed(1)).toBe(0);

        await pressUndo(async () => navigation.unreadForFeed(1) === 2);
    });
});

describe('articles synced after the list was opened', () => {
    async function pull(entry: StoredEntry, highWaterMark: number) {
        vi.mocked(fetchSync).mockResolvedValueOnce({
            states: [{ ...entry, offline: true }],
            next_page: null,
            cursor: '9',
            high_water_mark: highWaterMark,
            deleted: [],
            bootstrap: structuredClone(bootstrap),
        } as never);
        vi.mocked(fetchEntryBatch).mockResolvedValueOnce([entry] as never);
        await setMeta('cursor', '8');
        await setMeta('lastSyncAt', new Date().toISOString());
        await useSyncStore().sync();
        expect(await db.entries.get(entry.id)).toBeDefined();
    }

    beforeEach(async () => {
        await setMeta('highWaterMark', 50);
        await db.entries.put(stored(1, 11));
    });

    it('stay unread when it is marked as read', async () => {
        const entries = useEntriesStore();
        await entries.open({ view: 'unread', feed_id: 1 });
        await pull(stored(2, 12), 60);

        await entries.markAllRead();

        expect((await db.entries.get(1))?.is_read).toBe(true);
        expect((await db.entries.get(2))?.is_read).toBe(false);
        const queued = (await db.outbox.toArray()).map((i) => i.mutation);
        expect(queued).toMatchObject([
            { type: 'entries.mark_read', max_id: 50 },
        ]);
    });

    it('are marked one by one when they were paged into the list', async () => {
        const entries = useEntriesStore();
        await entries.open({ view: 'unread', feed_id: 1 });
        await pull(stored(2, 10), 60);
        entries.entries.push(stored(2, 10));

        await entries.markAllRead();

        expect((await db.entries.get(2))?.is_read).toBe(true);
        const queued = (await db.outbox.toArray()).map((i) => i.mutation);
        expect(queued).toMatchObject([
            { type: 'entry.set', entry_id: 2, field: 'read', value: true },
            { type: 'entries.mark_read', max_id: 50 },
        ]);
        await pressUndo(async () => (await db.outbox.count()) === 0);
        expect((await db.entries.get(2))?.is_read).toBe(false);
    });

    it('count as known when they only came back to the device', async () => {
        await pull(stored(2, 10), 50);
        const entries = useEntriesStore();
        await entries.open({ view: 'unread', feed_id: 1 });

        await entries.markAllRead();

        expect((await db.entries.get(2))?.is_read).toBe(true);
    });
});

describe('swipes on a row', () => {
    it('offer to undo the change', async () => {
        await db.entries.put(stored(1, 11));
        const entries = useEntriesStore();
        await entries.open({ view: 'unread', feed_id: 1 });

        await entries.toggleWithUndo(entries.find(1)!, 'starred');
        expect((await db.entries.get(1))?.is_starred).toBe(true);
        await pressUndo(async () => !(await db.entries.get(1))?.is_starred);

        expect(entries.find(1)?.is_starred).toBe(false);
    });
});

describe('saveLink', () => {
    it('refuses an address the server would reject', async () => {
        const saved = await useEntriesStore().saveLink(
            `https://example.org/${'a'.repeat(2000)}`,
            'Zu lang',
        );

        expect(saved).toBe(false);
        expect(await db.outbox.count()).toBe(0);
    });
});
