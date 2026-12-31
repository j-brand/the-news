import type {
    Entry,
    EntryDetail,
    EntryRating,
    EntryState,
    ListScope,
} from '../api/types';
import { pendingEntryIds } from '../sync/outbox';
import { db } from './schema';
import type { StoredEntry } from './schema';

/** Which feeds a scope covers; built from the subscriptions. */
export type FeedContext = {
    subscribedFeeds: Set<number>;
    feedsOfFolder: (folderId: number) => Set<number>;
    /** Feeds of the folders in "my feed". */
    myFeedFeeds: Set<number>;
};

/** Same value as the server's EntryQuery::MY_FEED_MIN_RELEVANCE. */
export const MY_FEED_MIN_RELEVANCE = 2;

/** In "my feed": from one of its folders and rated important (unrated ones are not). */
export function inMyFeed(
    entry: Pick<Entry, 'feed_id'> & EntryRating,
    context: Pick<FeedContext, 'myFeedFeeds'>,
): boolean {
    return (
        context.myFeedFeeds.has(entry.feed_id) &&
        (entry.relevance ?? -1) >= MY_FEED_MIN_RELEVANCE
    );
}

/** Keyset position: the last listed entry. */
export type ListPosition = Pick<Entry, 'published_at' | 'id'>;

/** Same rules as the server's EntryQuery::scope(). */
export function matchesScope(
    entry: Entry & { saved_search_ids?: number[] },
    scope: ListScope,
    context: FeedContext,
): boolean {
    switch (scope.view) {
        case 'unread':
            if (entry.is_read) {
                return false;
            }
            break;
        case 'starred':
            if (!entry.is_starred) {
                return false;
            }
            break;
        case 'later':
            if (!entry.is_read_later) {
                return false;
            }
            break;
    }

    if (
        (scope.view === 'all' || scope.view === 'unread') &&
        !context.subscribedFeeds.has(entry.feed_id)
    ) {
        return false;
    }

    if (scope.feed_id !== undefined && entry.feed_id !== scope.feed_id) {
        return false;
    }

    if (
        scope.tag_id !== undefined &&
        !(entry.tag_ids ?? []).includes(scope.tag_id)
    ) {
        return false;
    }

    if (
        scope.saved_search_id !== undefined &&
        !(entry.saved_search_ids ?? []).includes(scope.saved_search_id)
    ) {
        return false;
    }

    if (scope.my_feed && !inMyFeed(entry, context)) {
        return false;
    }

    return (
        scope.folder_id === undefined ||
        context.feedsOfFolder(scope.folder_id).has(entry.feed_id)
    );
}

/**
 * A page of a list from the offline store, in (published_at, id) order.
 */
export async function listLocal(
    scope: ListScope,
    context: FeedContext,
    options: {
        after?: ListPosition;
        limit: number;
        oldestFirst: boolean;
        /** "Only important" (see isImportant). */
        minRelevance?: number;
        /**
         * Given: end the page where the content of an entry is still being
         * fetched, and call this, so the caller can go on at the server
         * instead of skipping it.
         */
        onMissing?: () => void;
    },
): Promise<StoredEntry[]> {
    const index = db.entries.where('[published_at+id]');
    const { after, oldestFirst } = options;

    // Without a position the whole index, unbounded: a range with the shared
    // Dexie.maxKey array twice is a cycle to spec-strict IndexedDB.
    const range = after
        ? oldestFirst
            ? index.above([after.published_at, after.id])
            : index.below([after.published_at, after.id])
        : db.entries.orderBy('[published_at+id]');

    const belongs = (e: StoredEntry) =>
        matchesScope(e, scope, context) &&
        (options.minRelevance === undefined ||
            isImportant(e, options.minRelevance));

    return (oldestFirst ? range : range.reverse())
        .until((e) => {
            if (!options.onMissing || e.has_content || !belongs(e)) {
                return false;
            }

            options.onMissing();

            return true;
        })
        .filter((e) => e.has_content && belongs(e))
        .limit(options.limit)
        .toArray();
}

/**
 * Applies pulled states. Entries the server no longer wants on the device are
 * removed; flags of entries with queued local changes are left alone.
 * Returns the ids that are new on the device.
 */
export async function applyStates(states: EntryState[]): Promise<number[]> {
    const added: number[] = [];

    // Pending ids are read in the same transaction, so a change queued while
    // the pull was in flight is not overwritten.
    await db.transaction('rw', db.entries, db.outbox, async () => {
        const pending = await pendingEntryIds();
        const existing = await db.entries.bulkGet(states.map((s) => s.id));
        const puts: StoredEntry[] = [];
        const deletes: number[] = [];

        states.forEach((state, i) => {
            const local = existing[i];

            if (!state.offline) {
                if (local && !pending.has(state.id)) {
                    deletes.push(state.id);
                }

                return;
            }

            const flags = pending.has(state.id)
                ? {}
                : {
                      is_read: state.is_read,
                      is_starred: state.is_starred,
                      is_read_later: state.is_read_later,
                      read_changed_at: state.read_changed_at,
                      tag_ids: state.tag_ids ?? [],
                      feedback: state.feedback ?? null,
                  };

            // Last-write-wins for "read" on the device too: covers "mark all as
            // read", which is not tracked per entry in the outbox.
            if (local && localReadIsNewer(local, state)) {
                Object.assign(flags, {
                    is_read: local.is_read,
                    read_changed_at: local.read_changed_at,
                });
            }
            const savedSearchIds = state.saved_search_ids ?? [];
            // Set by the server only, so taken over even with local changes queued.
            const rating = ratingOf(state);

            if (local) {
                puts.push({
                    ...local,
                    ...flags,
                    ...rating,
                    published_at: state.published_at,
                    content_rev: state.content_rev,
                    saved_search_ids: savedSearchIds,
                    // Content changed on the server: fetch it again.
                    stale:
                        local.has_content &&
                        (local.stale === true ||
                            local.content_rev !== state.content_rev),
                });

                return;
            }

            added.push(state.id);
            puts.push({
                id: state.id,
                feed_id: state.feed_id,
                published_at: state.published_at,
                is_read: state.is_read,
                is_starred: state.is_starred,
                is_read_later: state.is_read_later,
                read_changed_at: state.read_changed_at,
                content_rev: state.content_rev,
                tag_ids: state.tag_ids ?? [],
                feedback: state.feedback ?? null,
                feed_title: '',
                title: null,
                url: null,
                author: null,
                summary: null,
                thumbnail_url: null,
                content_html: null,
                has_full_text: false,
                audio: null,
                has_content: false,
                stale: false,
                images_cached: false,
                saved_search_ids: savedSearchIds,
                ...rating,
            });
        });

        await db.entries.bulkPut(puts);
        await db.entries.bulkDelete(deletes);
    });

    return added;
}

export function ratingOf(entry: EntryRating): Required<EntryRating> {
    return {
        story_id: entry.story_id ?? null,
        relevance: entry.relevance ?? null,
        topic: entry.topic ?? null,
        ai_summary: entry.ai_summary ?? null,
    };
}

/** "Only important": rated at least this relevant, or not rated at all. */
export function isImportant(entry: EntryRating, minRelevance: number): boolean {
    return (
        entry.relevance === null ||
        entry.relevance === undefined ||
        entry.relevance >= minRelevance
    );
}

function localReadIsNewer(local: StoredEntry, state: EntryState): boolean {
    return (
        local.read_changed_at !== null &&
        (state.read_changed_at === null ||
            local.read_changed_at > state.read_changed_at)
    );
}

/**
 * Entries whose content is still to be fetched, in the order they are most
 * likely to be read: "my feed", then saved ones, then the rest, each newest
 * first.
 */
export async function idsWithoutContent(
    context: Pick<FeedContext, 'myFeedFeeds'>,
): Promise<number[]> {
    const rows = await db.entries
        .filter((e) => !e.has_content || e.stale === true)
        .toArray();
    const rank = (e: StoredEntry) =>
        !e.is_read && inMyFeed(e, context)
            ? 0
            : e.is_read_later || e.is_starred
              ? 1
              : 2;

    return rows
        .sort(
            (a, b) =>
                rank(a) - rank(b) ||
                b.published_at.localeCompare(a.published_at) ||
                b.id - a.id,
        )
        .map((e) => e.id);
}

/** Fills in content from the batch endpoint; flags stay as they are locally. */
export async function storeContent(details: EntryDetail[]): Promise<void> {
    await db.transaction('rw', db.entries, async () => {
        for (const detail of details) {
            await db.entries.update(detail.id, {
                feed_title: detail.feed_title,
                title: detail.title,
                url: detail.url,
                author: detail.author,
                summary: detail.summary,
                thumbnail_url: detail.thumbnail_url,
                content_html: detail.content_html,
                has_full_text: detail.has_full_text,
                audio: detail.audio ?? null,
                content_rev: detail.content_rev,
                has_content: true,
                stale: false,
                images_cached: false,
            });
        }
    });
}

/**
 * Keeps the offline set within its limits: newest unread entries of
 * subscribed feeds, newest starred/read-later entries, entries read recently,
 * and anything with a queued change.
 */
export async function prune(
    subscribedFeeds: Set<number>,
    pending: Set<number>,
    limits: { unread: number; saved: number; readDays: number },
): Promise<void> {
    const readCutoff = new Date(
        Date.now() - limits.readDays * 86400_000,
    ).toISOString();
    const keep = new Set(pending);
    let unread = 0;
    let saved = 0;

    // Newest first, so the limits keep the most recent entries.
    await db.entries
        .orderBy('[published_at+id]')
        .reverse()
        .each((e) => {
            // Same set as the server's offline condition: tagged entries are kept too.
            const isSaved =
                e.is_starred || e.is_read_later || (e.tag_ids?.length ?? 0) > 0;

            if (isSaved && saved < limits.saved) {
                saved++;
                keep.add(e.id);
            }

            if (
                !e.is_read &&
                subscribedFeeds.has(e.feed_id) &&
                unread < limits.unread
            ) {
                unread++;
                keep.add(e.id);
            }

            if (e.is_read && (e.read_changed_at ?? '') > readCutoff) {
                keep.add(e.id);
            }
        });

    const all = (await db.entries.toCollection().primaryKeys()) as number[];
    await db.entries.bulkDelete(all.filter((id) => !keep.has(id)));
}
