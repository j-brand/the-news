import { ApiError } from '../api/errors';
import type { Mutation, MutationResult } from '../api/types';
import { db, getMeta } from '../db/schema';

/**
 * Persistent queue of mutations made in the reader. Shared by the app and
 * the service worker (background sync), so it must not touch `window`.
 */

export type MutationSender = (
    mutations: Mutation[],
    userId: number | undefined,
) => Promise<MutationResult>;

/**
 * Stores a plain copy: IndexedDB cannot clone Vue's reactive proxies, which
 * easily end up inside a mutation (e.g. the current list scope).
 */
export async function enqueue(mutation: Mutation): Promise<void> {
    await db.outbox.add({
        mutation: JSON.parse(JSON.stringify(mutation)) as Mutation,
        userId: await getMeta('userId'),
    });
}

export function pendingCount(): Promise<number> {
    return db.outbox.count();
}

/** Entries with a queued change; a pulled state must not overwrite them. */
export async function pendingEntryIds(): Promise<Set<number>> {
    const items = await db.outbox.toArray();

    return new Set(
        items.flatMap(({ mutation }) =>
            'entry_id' in mutation ? [mutation.entry_id] : [],
        ),
    );
}

/**
 * Sends queued mutations oldest first, in batches of one account, and removes
 * the ones the server acknowledged (applied or already known). Returns the
 * last response, which carries fresh counters, or null when nothing was
 * queued. A batch the server rejects as invalid (422) or as belonging to
 * another account (409) is dropped, so it cannot block the queue.
 */
export async function flushOutbox(
    send: MutationSender,
    batchSize = 100,
): Promise<MutationResult | null> {
    let last: MutationResult | null = null;

    for (;;) {
        const queued = await db.outbox
            .orderBy('seq')
            .limit(batchSize)
            .toArray();
        const items = queued.filter(
            (item) => item.userId === queued[0]?.userId,
        );
        const seqs = items.map((item) => item.seq as number);

        if (items.length === 0) {
            return last;
        }

        try {
            last = await send(
                items.map((item) => item.mutation),
                items[0]?.userId,
            );
        } catch (error) {
            if (
                error instanceof ApiError &&
                [409, 422].includes(error.status)
            ) {
                console.warn('Dropping rejected mutations', items);
                await db.outbox.bulkDelete(seqs);

                continue;
            }

            throw error;
        }

        const acknowledged = new Set([...last.applied, ...last.skipped]);
        const done = items.filter((item) => acknowledged.has(item.mutation.id));

        if (done.length === 0) {
            return last;
        }

        await db.outbox.bulkDelete(done.map((item) => item.seq as number));
    }
}
