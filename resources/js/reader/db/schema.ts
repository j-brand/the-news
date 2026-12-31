import Dexie from 'dexie';
import type { EntityTable } from 'dexie';
import type {
    Bootstrap,
    CinemaSnapshot,
    EntryDetail,
    Mutation,
} from '../api/types';

/**
 * An entry kept for offline reading. Rows arrive in two steps: the sync sends
 * the state (`has_content` false), the content batch fills in the rest.
 */
export type StoredEntry = EntryDetail & {
    has_content: boolean;
    /** The content changed on the server; the old one stays readable until it is fetched again. */
    stale?: boolean;
    images_cached: boolean;
    /** Saved searches this entry matches (precomputed on the server). */
    saved_search_ids: number[];
};

export type OutboxItem = {
    seq?: number;
    mutation: Mutation;
    /** Account the change was made in; the server refuses it for another one (409). */
    userId?: number;
    /** Not sent before this time (ms), so the user can still take it back. */
    notBefore?: number;
};

/** Values in the `meta` store, by key. */
export type MetaValues = {
    bootstrap: Bootstrap;
    cinema: CinemaSnapshot;
    cursor: string | null;
    highWaterMark: number;
    /**
     * Entries of pulls whose content is not completely on the device yet, and
     * the high-water mark before them. Gone once everything is there.
     */
    incomplete: { mark: number; ids: number[] };
    lastSyncAt: string;
    userId: number;
    /** Copy of the XSRF cookie for the service worker's background sync. */
    xsrf: string;
};

type MetaRow = { key: keyof MetaValues; value: unknown };

class ReaderDatabase extends Dexie {
    entries!: EntityTable<StoredEntry, 'id'>;
    outbox!: EntityTable<OutboxItem, 'seq'>;
    meta!: EntityTable<MetaRow, 'key'>;

    constructor() {
        super('the-news');

        // Booleans cannot be indexed in IndexedDB; lists scan the
        // (published_at, id) index in order and filter, which is fast
        // enough for the few thousand rows kept offline.
        this.version(1).stores({
            entries: 'id, [published_at+id], feed_id',
            outbox: '++seq',
            meta: 'key',
        });

        // Rows stored before tags and saved searches existed get empty lists.
        this.version(2)
            .stores({})
            .upgrade((tx) =>
                tx
                    .table<StoredEntry, number>('entries')
                    .toCollection()
                    .modify((entry) => {
                        entry.tag_ids ??= [];
                        entry.saved_search_ids ??= [];
                    }),
            );

        // Claude's rating: rows stored before it existed are unrated.
        this.version(3)
            .stores({})
            .upgrade((tx) =>
                tx
                    .table<StoredEntry, number>('entries')
                    .toCollection()
                    .modify((entry) => {
                        entry.story_id ??= null;
                        entry.relevance ??= null;
                        entry.topic ??= null;
                        entry.ai_summary ??= null;
                    }),
            );

        // Podcast episodes: rows stored before the player have none (the
        // server bumps content_rev of entries with enclosures, so they refetch).
        this.version(4)
            .stores({})
            .upgrade((tx) =>
                tx
                    .table<StoredEntry, number>('entries')
                    .toCollection()
                    .modify((entry) => {
                        entry.audio ??= null;
                    }),
            );

        // "More / less like this": rows stored before it have no verdict.
        this.version(5)
            .stores({})
            .upgrade((tx) =>
                tx
                    .table<StoredEntry, number>('entries')
                    .toCollection()
                    .modify((entry) => {
                        entry.feedback ??= null;
                    }),
            );

        // Changed content stays readable: rows stored before are up to date.
        this.version(6)
            .stores({})
            .upgrade((tx) =>
                tx
                    .table<StoredEntry, number>('entries')
                    .toCollection()
                    .modify((entry) => {
                        entry.stale ??= false;
                    }),
            );
    }
}

export const db = new ReaderDatabase();

export async function getMeta<K extends keyof MetaValues>(
    key: K,
): Promise<MetaValues[K] | undefined> {
    const row = await db.meta.get(key);

    return row?.value as MetaValues[K] | undefined;
}

export async function setMeta<K extends keyof MetaValues>(
    key: K,
    value: MetaValues[K],
): Promise<void> {
    await db.meta.put({ key, value });
}
