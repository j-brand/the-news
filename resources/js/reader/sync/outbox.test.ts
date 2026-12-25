import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { reactive } from 'vue';
import { ApiError } from '../api/errors';
import type { Mutation, MutationResult } from '../api/types';
import { db, setMeta } from '../db/schema';
import {
    enqueue,
    flushOutbox,
    holdsExpired,
    releaseHolds,
    UNDO_MS,
    withdraw,
} from './outbox';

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

describe('a rejected mutation (422)', () => {
    it.each([0, 4, 9])(
        'at position %i is dropped alone and reported',
        async (bad) => {
            const ids = Array.from({ length: 10 }, (_, i) => `m${i}`);

            for (const id of ids) {
                await enqueue(markRead(id, { view: 'all' }));
            }

            const delivered: string[] = [];
            const rejected: string[] = [];

            await flushOutbox(
                async (mutations) => {
                    if (mutations.some((m) => m.id === `m${bad}`)) {
                        throw new ApiError(422);
                    }

                    delivered.push(...mutations.map((m) => m.id));

                    return result(mutations.map((m) => m.id));
                },
                (mutation) => rejected.push(mutation.id),
            );

            expect(delivered).toEqual(ids.filter((id) => id !== `m${bad}`));
            expect(rejected).toEqual([`m${bad}`]);
            expect(await db.outbox.count()).toBe(0);
        },
    );
});

describe('changes held back for "Undo"', () => {
    const send = vi.fn(async (mutations: Mutation[]) =>
        result(mutations.map((m) => m.id)),
    );
    const sent = () => send.mock.calls.flatMap(([m]) => m.map((x) => x.id));

    beforeEach(() => {
        send.mockClear();
        vi.useFakeTimers({ toFake: ['Date'], now: 1_000_000 });
    });

    afterEach(() => void vi.useRealTimers());

    it('wait, and later changes wait behind them', async () => {
        await enqueue(markRead('before', { view: 'all' }));
        await enqueue(markRead('held', { view: 'all' }), { undoable: true });
        await enqueue(markRead('after', { view: 'all' }));

        await flushOutbox(send);
        expect(sent()).toEqual(['before']);

        vi.setSystemTime(1_000_000 + UNDO_MS);
        await holdsExpired();
        await flushOutbox(send);
        expect(sent()).toEqual(['before', 'held', 'after']);
    });

    it('can be withdrawn until their time is up', async () => {
        const early = await enqueue(markRead('a', { view: 'all' }), {
            undoable: true,
        });
        const late = await enqueue(markRead('b', { view: 'all' }), {
            undoable: true,
        });

        expect(await withdraw([early])).toBe(true);
        vi.setSystemTime(1_000_000 + UNDO_MS);
        expect(await withdraw([late])).toBe(false);

        await flushOutbox(send);
        expect(sent()).toEqual(['b']);
    });

    it('go right away when released, or when the clock was set back', async () => {
        await enqueue(markRead('a', { view: 'all' }), { undoable: true });
        await releaseHolds();
        await flushOutbox(send);
        expect(sent()).toEqual(['a']);

        await enqueue(markRead('b', { view: 'all' }), { undoable: true });
        vi.setSystemTime(1_000);
        await flushOutbox(send);
        expect(sent()).toEqual(['a', 'b']);
    });
});
