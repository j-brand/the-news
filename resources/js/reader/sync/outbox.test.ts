import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { reactive } from 'vue';
import { ApiError } from '../api/errors';
import type { Mutation, MutationResult } from '../api/types';
import { db, setMeta } from '../db/schema';
import { enqueue, flushOutbox } from './outbox';

function markRead(id: string, scope: Record<string, unknown>): Mutation {
    return {
        id,
        client_ts: '2026-10-28T12:00:00.000Z',
        type: 'entries.mark_read',
        scope: scope as never,
        max_id: 10,
    };
}

function result(applied: string[]): MutationResult {
    return {
        applied,
        skipped: [],
        counts: { unread: {}, saved_searches: {}, starred: 0, read_later: 0 },
    };
}

beforeEach(async () => {
    await Promise.all([db.outbox.clear(), db.meta.clear()]);
    await setMeta('userId', 7);
});

describe('enqueue', () => {
    it('stores a plain copy of mutations holding reactive objects', async () => {
        // A reactive proxy cannot be cloned into IndexedDB (DataCloneError).
        await enqueue(markRead('a', reactive({ view: 'unread', feed_id: 3 })));

        const [item] = await db.outbox.toArray();
        expect(item.mutation).toMatchObject({
            scope: { view: 'unread', feed_id: 3 },
        });
        expect(item.userId).toBe(7);
    });
});

describe('flushOutbox', () => {
    it('sends batches of one account and removes acknowledged items', async () => {
        await enqueue(markRead('a', { view: 'all' }));
        await setMeta('userId', 8);
        await enqueue(markRead('b', { view: 'all' }));
        const send = vi.fn(
            async (mutations: Mutation[], _userId: number | undefined) =>
                result(mutations.map((m) => m.id)),
        );

        await flushOutbox(send);

        expect(
            send.mock.calls.map(([m, user]) => [m.map((x) => x.id), user]),
        ).toEqual([
            [['a'], 7],
            [['b'], 8],
        ]);
        expect(await db.outbox.count()).toBe(0);
    });

    it('drops a batch that belongs to another account (409)', async () => {
        await enqueue(markRead('a', { view: 'all' }));

        await flushOutbox(async () => {
            throw new ApiError(409);
        });

        expect(await db.outbox.count()).toBe(0);
    });

    it('keeps everything when the network fails', async () => {
        await enqueue(markRead('a', { view: 'all' }));

        await expect(
            flushOutbox(async () => {
                throw new TypeError('Failed to fetch');
            }),
        ).rejects.toThrow('Failed to fetch');

        expect(await db.outbox.count()).toBe(1);
    });
});
