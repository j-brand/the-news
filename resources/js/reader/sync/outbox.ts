import { ApiError } from '../api/errors';
import type { Mutation, MutationResult } from '../api/types';
import { db, getMeta } from '../db/schema';
import type { OutboxItem } from '../db/schema';

/**
 * Persistent queue of mutations made in the reader. Shared by the app and
 * the service worker (background sync), so it must not touch `window`.
 */

export type MutationSender = (
    mutations: Mutation[],
    userId: number | undefined,
) => Promise<MutationResult>;

/** How long "Undo" is offered and the change held back on the device. */
export const UNDO_MS = 7000;

/**
 * Stores a plain copy: IndexedDB cannot clone Vue's reactive proxies, which
 * easily end up inside a mutation (e.g. the current list scope). Returns the
 * position in the queue, for withdraw().
 */
export async function enqueue(
    mutation: Mutation,
    options: { undoable?: boolean } = {},
): Promise<number> {
    const seq = await db.outbox.add({
        mutation: JSON.parse(JSON.stringify(mutation)) as Mutation,
        userId: await getMeta('userId'),
        ...(options.undoable ? { notBefore: Date.now() + UNDO_MS } : {}),
    });

    return seq as number;
}

/** Whether a change is still held back; a clock set back must not hold it for longer. */
function isHeld(item: OutboxItem, now: number): boolean {
    const left = (item.notBefore ?? 0) - now;

    return left > 0 && left <= UNDO_MS;
}

/**
 * Takes changes back that were queued as undoable. False when it is too
 * late: one of them was sent or is about to be; then none is taken back.
 */
export function withdraw(seqs: number[]): Promise<boolean> {
    return db.transaction('rw', db.outbox, async () => {
        const now = Date.now();
        const items = await db.outbox.bulkGet(seqs);

        if (!items.every((item) => item !== undefined && isHeld(item, now))) {
            return false;
        }

        await db.outbox.bulkDelete(seqs);

        return true;
    });
}

/**
 * Resolves once the changes held back now are free to go (or withdrawn or
 * released). Later ones do not extend the wait, or marking list after list
 * would keep everything from being sent.
 */
export async function holdsExpired(): Promise<void> {
    const waitingFor = (await db.outbox.toArray())
        .filter((item) => isHeld(item, Date.now()))
        .map((item) => item.seq as number);

    while (
        (await db.outbox.bulkGet(waitingFor)).some(
            (item) => item !== undefined && isHeld(item, Date.now()),
        )
    ) {
        await new Promise((resolve) => setTimeout(resolve, 250));
    }
}

/** Whether a "mark all as read" has not reached the server: its counters are then too high. */
export async function hasUnsentMarkRead(): Promise<boolean> {
    const count = await db.outbox
        .filter(({ mutation }) => mutation.type === 'entries.mark_read')
        .count();

    return count > 0;
}

/** Lets held changes go right away (before logging out). */
export async function releaseHolds(): Promise<void> {
    await db.outbox
        .filter((item) => item.notBefore !== undefined)
        .modify((item) => {
            delete item.notBefore;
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
 * queued. Stops at a change that is held back for "Undo", so the order stays.
 *
 * Nothing may block the queue: a batch of another account (409) is dropped.
 * One the server rejects as invalid (422) is split until the invalid
 * mutation is alone; only that one is dropped and reported.
 */
export async function flushOutbox(
    send: MutationSender,
    onRejected: (mutation: Mutation) => void = () => {},
    batchSize = 100,
): Promise<MutationResult | null> {
    let last: MutationResult | null = null;
    let size = batchSize;

    for (;;) {
        // Before reading: withdraw() refuses from this moment on.
        const now = Date.now();
        const oldest = await db.outbox.orderBy('seq').limit(size).toArray();
        const firstHeld = oldest.findIndex((item) => isHeld(item, now));
        const queued = firstHeld === -1 ? oldest : oldest.slice(0, firstHeld);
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
            const status = error instanceof ApiError ? error.status : null;

            if (status === 422 && items.length > 1) {
                size = Math.ceil(items.length / 2);

                continue;
            }

            if (status === 409 || status === 422) {
                console.warn('Dropping rejected mutations', items);
                await db.outbox.bulkDelete(seqs);

                if (status === 422) {
                    onRejected(items[0].mutation);
                    size = batchSize;
                }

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
