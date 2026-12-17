<?php

namespace App\Services\Sync;

use App\Models\User;
use App\Models\UserEntry;
use App\Services\Reader\EntryQuery;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Pull side of the offline sync: which entry states the PWA has to update.
 *
 * Only small state rows are sent; the client then fetches the content of
 * entries it keeps but does not have yet (content batch endpoint).
 *
 * Cursor: rows carry the `xid8` of the transaction that last wrote them. A
 * sync started at cursor C returns every row with `txid >= C` and hands out
 * `pg_snapshot_xmin(pg_current_snapshot())` as the next cursor. Transactions
 * still running at that moment get a txid >= xmin, so nothing slips through;
 * rows may be sent twice, which the client applies idempotently.
 *
 * The high-water mark (see EntryQuery::highWaterMark()) is taken at the start
 * as well, so "mark all as read" sent from the offline store never touches
 * entries the device has not seen.
 *
 * Without a cursor (first sync, or after a reset) only the offline set is sent:
 * newest unread entries of subscribed feeds, starred/read-later entries, and
 * entries read in the last days, each within its limit.
 */
class PullService
{
    /**
     * Whether a row belongs on the device at all (limits aside).
     * Bindings: user id, read cutoff.
     */
    private const string OFFLINE_CONDITION = <<<'SQL'
        NOT user_entries.is_hidden AND (
            user_entries.is_starred
            OR user_entries.is_read_later
            OR EXISTS (SELECT 1 FROM entry_tag WHERE entry_tag.user_id = user_entries.user_id AND entry_tag.entry_id = user_entries.entry_id)
            OR (NOT user_entries.is_read AND user_entries.feed_id IN (SELECT feed_id FROM subscriptions WHERE subscriptions.user_id = ?))
            OR (user_entries.is_read AND user_entries.read_changed_at > ?)
        )
    SQL;

    public function __construct(private readonly EntryQuery $entries) {}

    /**
     * @return array{states: list<array<string, mixed>>, next_page: string|null, cursor: string, high_water_mark: int}
     */
    public function page(User $user, ?string $since, ?SyncPage $page = null): array
    {
        // Taken before reading rows: everything up to the mark is either in this sync or an earlier one.
        $page ??= new SyncPage($this->snapshotXmin(), $this->entries->highWaterMark(), 0);
        $pageSize = (int) config('thenews.offline.sync_page_size');

        $query = UserEntry::query()
            ->where('user_entries.user_id', $user->id)
            ->where('user_entries.id', '>', $page->afterId)
            ->select([
                'user_entries.id', 'entry_id', 'feed_id', 'published_at',
                'is_read', 'is_starred', 'is_read_later', 'read_changed_at', 'content_rev',
                'story_id', 'relevance', 'topic', 'ai_summary', 'feedback',
            ])
            ->selectRaw('('.self::OFFLINE_CONDITION.') as offline', $this->offlineBindings($user))
            ->selectRaw(
                '(SELECT coalesce(json_agg(saved_search_id), \'[]\') FROM saved_search_entries
                  WHERE saved_search_entries.user_id = user_entries.user_id
                  AND saved_search_entries.entry_id = user_entries.entry_id)::text as saved_search_ids',
            )
            ->withTagIds()
            ->orderBy('user_entries.id')
            ->limit($pageSize + 1);

        if ($since !== null) {
            $query->whereRaw('user_entries.txid >= ?::xid8', [$since]);
        } else {
            $this->limitToInitialSet($query, $user);
        }

        $rows = $query->get();
        $hasMore = $rows->count() > $pageSize;
        $rows = $rows->take($pageSize);

        /** @var UserEntry|null $last */
        $last = $rows->last();

        return [
            'states' => array_values($rows->map(fn (UserEntry $row): array => [
                'id' => $row->entry_id,
                'feed_id' => $row->feed_id,
                'published_at' => $row->published_at->toIso8601ZuluString(),
                'is_read' => $row->is_read,
                'is_starred' => $row->is_starred,
                'is_read_later' => $row->is_read_later,
                'read_changed_at' => $row->read_changed_at?->toIso8601ZuluString('millisecond'),
                'content_rev' => $row->content_rev,
                'saved_search_ids' => json_decode((string) $row->getAttribute('saved_search_ids'), true),
                'tag_ids' => $row->tagIds(),
                // Claude's rating; arrives after delivery (EntryEnricher).
                'story_id' => $row->story_id,
                'relevance' => $row->relevance,
                'topic' => $row->topic,
                'ai_summary' => $row->ai_summary,
                'feedback' => $row->feedback,
                // False: the client drops the entry (hidden, read long ago, …).
                'offline' => (bool) $row->getAttribute('offline'),
            ])->all()),
            'next_page' => $hasMore && $last !== null
                ? (new SyncPage($page->cursor, $page->highWaterMark, $last->id))->encode()
                : null,
            'cursor' => $page->cursor,
            // For "mark all as read" from the offline store.
            'high_water_mark' => $page->highWaterMark,
        ];
    }

    /**
     * Entries removed from the user since the cursor (retention purge). Rows
     * delivered again afterwards (re-subscribed) are not reported.
     *
     * @return list<int>
     */
    public function deletedSince(User $user, string $since): array
    {
        return array_values(DB::table('sync_tombstones')
            ->where('sync_tombstones.user_id', $user->id)
            ->where('entity', 'entry')
            ->whereRaw('sync_tombstones.txid >= ?::xid8', [$since])
            ->whereNotExists(fn ($q) => $q->selectRaw('1')
                ->from('user_entries')
                ->whereColumn('user_entries.user_id', 'sync_tombstones.user_id')
                ->whereColumn('user_entries.entry_id', 'sync_tombstones.entity_id'))
            ->distinct()
            ->pluck('entity_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all());
    }

    private function snapshotXmin(): string
    {
        /** @var object{xmin: string} $row */
        $row = DB::selectOne('SELECT pg_snapshot_xmin(pg_current_snapshot())::text AS xmin');

        return $row->xmin;
    }

    /**
     * @return list<mixed>
     */
    private function offlineBindings(User $user): array
    {
        return [$user->id, $this->readCutoff()];
    }

    private function readCutoff(): CarbonInterface
    {
        return now()->subDays((int) config('thenews.offline.read_days'));
    }

    /**
     * First sync: the offline set, with unread and saved entries capped at
     * their newest N (by publish time).
     *
     * @param  Builder<UserEntry>  $query
     */
    private function limitToInitialSet(Builder $query, User $user): void
    {
        $subscribedFeeds = $user->subscriptions()->select('feed_id');

        $unreadThreshold = $this->threshold(
            UserEntry::query()->where('user_id', $user->id)->where('is_hidden', false)
                ->where('is_read', false)->whereIn('feed_id', $subscribedFeeds),
            (int) config('thenews.offline.unread_limit'),
        );
        $savedThreshold = $this->threshold(
            UserEntry::query()->where('user_id', $user->id)->where('is_hidden', false)
                ->where(fn (Builder $q) => $this->savedCondition($q)),
            (int) config('thenews.offline.saved_limit'),
        );

        $query->where('is_hidden', false)->where(function (Builder $q) use ($subscribedFeeds, $unreadThreshold, $savedThreshold): void {
            $q->where(function (Builder $unread) use ($subscribedFeeds, $unreadThreshold): void {
                $unread->where('is_read', false)->whereIn('feed_id', $subscribedFeeds);
                if ($unreadThreshold !== null) {
                    $unread->where('published_at', '>=', $unreadThreshold);
                }
            })->orWhere(function (Builder $saved) use ($savedThreshold): void {
                $saved->where(fn (Builder $s) => $this->savedCondition($s));
                if ($savedThreshold !== null) {
                    $saved->where('published_at', '>=', $savedThreshold);
                }
            })->orWhere(function (Builder $read): void {
                $read->where('is_read', true)->where('read_changed_at', '>', $this->readCutoff());
            });
        });
    }

    /**
     * Kept regardless of read state: starred, read later or tagged.
     *
     * @param  Builder<UserEntry>  $query
     */
    private function savedCondition(Builder $query): void
    {
        $query->where('is_starred', true)
            ->orWhere('is_read_later', true)
            ->orWhereExists(fn ($tags) => $tags->selectRaw('1')
                ->from('entry_tag')
                ->whereColumn('entry_tag.user_id', 'user_entries.user_id')
                ->whereColumn('entry_tag.entry_id', 'user_entries.entry_id'));
    }

    /**
     * Publish time of the N-th newest row, or null when there are fewer rows.
     *
     * @param  Builder<UserEntry>  $query
     */
    private function threshold(Builder $query, int $limit): ?CarbonInterface
    {
        /** @var UserEntry|null $row */
        $row = $query->orderByDesc('published_at')->offset($limit - 1)->first(['published_at']);

        return $row?->published_at;
    }
}
