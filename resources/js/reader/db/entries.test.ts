import { beforeEach, describe, expect, it } from 'vite-plus/test';
import type { EntryState } from '../api/types';
import { enqueue } from '../sync/outbox';
import Dexie from 'dexie';
import {
    applyStates,
    idsWithoutContent,
    listLocal,
    prune,
    storeContent,
} from './entries';
import { db } from './schema';
import type { StoredEntry } from './schema';

function stored(id: number, overrides: Partial<StoredEntry> = {}): StoredEntry {
    return {
        id,
        feed_id: 1,
        feed_title: 'Feed',
        title: `Eintrag ${id}`,
        url: null,
        author: null,
        summary: null,
        thumbnail_url: null,
        content_html: '<p>x</p>',
        has_full_text: false,
        published_at: `2026-10-${String(10 + (id % 18)).padStart(2, '0')}T10:00:00Z`,
        is_read: false,
        is_starred: false,
        is_read_later: false,
        read_changed_at: null,
        content_rev: 0,
        tag_ids: [],
        saved_search_ids: [],
        has_content: true,
        images_cached: false,
        ...overrides,
    };
}

function state(id: number, overrides: Partial<EntryState> = {}): EntryState {
    return {
        id,
        feed_id: 1,
        published_at: stored(id).published_at,
        is_read: false,
        is_starred: false,
        is_read_later: false,
        read_changed_at: null,
        content_rev: 0,
        tag_ids: [],
        saved_search_ids: [],
        offline: true,
        ...overrides,
    };
}

beforeEach(async () => {
    await Promise.all([db.entries.clear(), db.outbox.clear(), db.meta.clear()]);
});

describe('applyStates', () => {
    it('takes over server flags for entries without local changes', async () => {
        await db.entries.put(stored(1));

        await applyStates([state(1, { is_starred: true })]);

        expect((await db.entries.get(1))?.is_starred).toBe(true);
    });

    it('leaves entries with a queued change alone', async () => {
        await db.entries.put(stored(1, { is_starred: true }));
        await enqueue({
            id: 'm',
            client_ts: 'x',
            type: 'entry.set',
            entry_id: 1,
            field: 'starred',
            value: true,
        });

        await applyStates([state(1, { is_starred: false })]);

        expect((await db.entries.get(1))?.is_starred).toBe(true);
    });

    it('keeps a newer local read state (e.g. after mark all as read)', async () => {
        await db.entries.put(
            stored(1, {
                is_read: true,
                read_changed_at: '2026-10-28T12:00:05.000Z',
            }),
        );

        await applyStates([
            state(1, {
                is_read: false,
                read_changed_at: '2026-10-28T12:00:00.000Z',
            }),
        ]);

        expect((await db.entries.get(1))?.is_read).toBe(true);
    });

    it('applies a newer server read state', async () => {
        await db.entries.put(
            stored(1, {
                is_read: true,
                read_changed_at: '2026-10-28T12:00:00.000Z',
            }),
        );

        await applyStates([
            state(1, {
                is_read: false,
                read_changed_at: '2026-10-28T13:00:00.000Z',
            }),
        ]);

        expect((await db.entries.get(1))?.is_read).toBe(false);
    });

    it('takes over a rating even while a change is queued', async () => {
        await db.entries.put(stored(1));
        await enqueue({
            id: 'm',
            client_ts: 'x',
            type: 'entry.set',
            entry_id: 1,
            field: 'starred',
            value: true,
        });

        await applyStates([
            state(1, {
                story_id: 4,
                relevance: 2,
                topic: 'Politik',
                ai_summary: 'Kurz.',
            }),
        ]);

        expect(await db.entries.get(1)).toMatchObject({
            story_id: 4,
            relevance: 2,
            topic: 'Politik',
            ai_summary: 'Kurz.',
        });
    });

    it('keeps changed content readable until it is fetched again', async () => {
        await db.entries.put(stored(1));

        await applyStates([state(1, { content_rev: 1 })]);
        // Nothing new the next time, but the fetch is still due.
        await applyStates([state(1, { content_rev: 1 })]);

        expect(await db.entries.get(1)).toMatchObject({
            has_content: true,
            stale: true,
            content_html: '<p>x</p>',
        });
        expect(await idsWithoutContent({ myFeedFeeds: new Set() })).toEqual([
            1,
        ]);

        await storeContent([{ ...stored(1), content_html: '<p>neu</p>' }]);

        expect(await db.entries.get(1)).toMatchObject({
            stale: false,
            content_html: '<p>neu</p>',
        });
        expect(await idsWithoutContent({ myFeedFeeds: new Set() })).toEqual([]);
    });

    it('removes entries the server no longer wants on the device', async () => {
        await db.entries.put(stored(1));

        await applyStates([state(1, { offline: false })]);

        expect(await db.entries.get(1)).toBeUndefined();
    });
});

describe('prune', () => {
    it('keeps saved and tagged entries and the newest unread ones', async () => {
        await db.entries.bulkPut([
            stored(1, {
                is_read: true,
                read_changed_at: '2026-01-01T00:00:00.000Z',
            }),
            stored(2, { is_read: true, tag_ids: [5] }),
            stored(3, { is_read: true, is_starred: true }),
            stored(4),
            stored(5),
        ]);

        await prune(new Set([1]), new Set(), {
            unread: 1,
            saved: 10,
            readDays: 7,
        });

        expect(
            ((await db.entries.toCollection().primaryKeys()) as number[]).sort(
                (a, b) => a - b,
            ),
        ).toEqual([2, 3, 5]);
    });
});

describe('listLocal', () => {
    it('keeps important and unrated entries for "only important"', async () => {
        await db.entries.bulkPut([
            stored(1, { relevance: 3 }),
            stored(2, { relevance: 1 }),
            stored(3, { relevance: null }),
        ]);

        const rows = await listLocal(
            { view: 'unread' },
            {
                subscribedFeeds: new Set([1]),
                feedsOfFolder: () => new Set(),
                myFeedFeeds: new Set(),
            },
            { limit: 10, oldestFirst: true, minRelevance: 2 },
        );

        expect(rows.map((e) => e.id)).toEqual([1, 3]);
    });

    it('lists only rated important entries of my feed folders in "my feed"', async () => {
        await db.entries.bulkPut([
            stored(1, { relevance: 2 }),
            stored(2, { relevance: 1 }),
            stored(3, { relevance: null }),
            stored(4, { relevance: 3, feed_id: 2 }),
            stored(5, { relevance: 3, is_read: true }),
        ]);

        const rows = await listLocal(
            { view: 'unread', my_feed: true },
            {
                subscribedFeeds: new Set([1, 2]),
                feedsOfFolder: () => new Set(),
                myFeedFeeds: new Set([1]),
            },
            { limit: 10, oldestFirst: true },
        );

        expect(rows.map((e) => e.id)).toEqual([1]);
    });

    describe('while content is still being fetched', () => {
        const context = {
            subscribedFeeds: new Set([1]),
            feedsOfFolder: () => new Set<number>(),
            myFeedFeeds: new Set<number>(),
        };
        const page = async (
            options: Partial<Parameters<typeof listLocal>[2]>,
        ) =>
            (
                await listLocal({ view: 'unread' }, context, {
                    limit: 10,
                    oldestFirst: false,
                    onMissing: () => {},
                    ...options,
                })
            ).map((e) => e.id);

        // Newest first: 5 (missing), 4, 3 (read, missing), 2 (missing), 1
        beforeEach(async () => {
            await db.entries.bulkPut([
                stored(1),
                stored(2, { has_content: false }),
                stored(3, { has_content: false, is_read: true }),
                stored(4),
                stored(5, { has_content: false }),
            ]);
        });

        it('ends the page at the first gap', async () => {
            await db.entries.update(5, { has_content: true });

            expect(await page({})).toEqual([5, 4]);
        });

        it('does not hide a gap at the top', async () => {
            expect(await page({})).toEqual([]);
        });

        it('ends a following page at a gap right away', async () => {
            expect(await page({ after: stored(4) })).toEqual([]);
        });

        it('does not start above a gap with the oldest first', async () => {
            await db.entries.update(1, { has_content: false });

            expect(await page({ oldestFirst: true })).toEqual([]);
        });

        it('skips gaps when asked for what the device holds', async () => {
            expect(await page({ onMissing: undefined })).toEqual([4, 1]);
        });
    });
});

describe('idsWithoutContent', () => {
    it('puts my feed first, then saved articles, each newest first', async () => {
        const missing = { has_content: false };
        await db.entries.bulkPut([
            stored(1, { ...missing, feed_id: 2 }),
            stored(2, { ...missing, relevance: 2 }),
            stored(3, { ...missing, relevance: 3 }),
            stored(4, { ...missing, relevance: 1 }),
            stored(5, { ...missing, feed_id: 2, is_starred: true }),
            stored(6, { ...missing, relevance: 3, is_read: true }),
            stored(7),
        ]);

        const ids = await idsWithoutContent({ myFeedFeeds: new Set([1]) });

        expect(ids).toEqual([3, 2, 5, 6, 4, 1]);
    });
});

describe('schema upgrade', () => {
    it('takes rows of the previous version as up to date', async () => {
        db.close();
        await Dexie.delete('the-news');
        const old = new Dexie('the-news');
        old.version(5).stores({
            entries: 'id, [published_at+id], feed_id',
            outbox: '++seq',
            meta: 'key',
        });
        await old.table('entries').put(stored(1));
        old.close();

        await db.open();

        expect(await db.entries.get(1)).toMatchObject({
            stale: false,
            has_content: true,
        });
    });
});
