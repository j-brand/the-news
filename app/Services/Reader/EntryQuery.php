<?php

namespace App\Services\Reader;

use App\Enums\EntryView;
use App\Models\User;
use App\Models\UserEntry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Entry lists of the reader, always scoped to one user. The same scope is
 * used for listing and for "mark all as read", so both see the same rows.
 */
class EntryQuery
{
    /**
     * Columns of `entries` needed for list rows (no content).
     */
    public const array LIST_COLUMNS = ['id', 'feed_id', 'title', 'url', 'author', 'summary', 'thumbnail_url', 'published_at'];

    /**
     * "My feed" lists articles Claude rated at least this relevant (the reader
     * applies the same value offline, see reader/db/entries.ts).
     */
    public const int MY_FEED_MIN_RELEVANCE = 2;

    /**
     * Visible rows of a list, optionally narrowed to one feed, folder or
     * saved search or tag, or to "my feed". One of another user is a 404.
     *
     * @return Builder<UserEntry>
     */
    public function scope(User $user, EntryView $view, ?int $feedId = null, ?int $folderId = null, ?int $savedSearchId = null, ?int $tagId = null, bool $myFeed = false): Builder
    {
        $query = UserEntry::query()
            ->where('user_entries.user_id', $user->id)
            ->where('is_hidden', false);

        match ($view) {
            EntryView::Unread => $query->where('is_read', false),
            EntryView::Starred => $query->where('is_starred', true),
            EntryView::Later => $query->where('is_read_later', true),
            EntryView::All => null,
        };

        if ($view->limitedToSubscriptions()) {
            $query->whereIn('feed_id', $user->subscriptions()->select('feed_id'));
        }

        if ($feedId !== null) {
            $query->where('feed_id', $feedId);
        }

        if ($folderId !== null) {
            $folder = $user->folders()->findOrFail($folderId);
            $query->whereIn('feed_id', $folder->subscriptions()->select('feed_id'));
        }

        if ($savedSearchId !== null) {
            $search = $user->savedSearches()->findOrFail($savedSearchId);
            $query->whereIn('user_entries.entry_id', DB::table('saved_search_entries')
                ->where('saved_search_id', $search->id)
                ->select('entry_id'));

            // Matches age out of a time-limited search.
            if ($search->max_age_days !== null) {
                $query->where('user_entries.published_at', '>', now()->subDays($search->max_age_days));
            }
        }

        if ($tagId !== null) {
            $tag = $user->tags()->findOrFail($tagId);
            $query->whereIn('user_entries.entry_id', DB::table('entry_tag')
                ->where('tag_id', $tag->id)
                ->select('entry_id'));
        }

        if ($myFeed) {
            $query->where('user_entries.relevance', '>=', self::MY_FEED_MIN_RELEVANCE)
                ->whereIn('user_entries.feed_id', $this->myFeedFeeds($user));
        }

        return $query;
    }

    /**
     * Feeds in "my feed": those in folders Claude rates, unless the folder
     * stays out of it.
     */
    public function myFeedFeeds(User $user): QueryBuilder
    {
        return DB::table('subscriptions')
            ->join('folders', 'folders.id', '=', 'subscriptions.folder_id')
            ->where('subscriptions.user_id', $user->id)
            ->where('folders.ai_enabled', true)
            ->where('folders.in_my_feed', true)
            ->select('subscriptions.feed_id');
    }

    /**
     * "Only important": rows Claude rated at least this relevant, plus rows it
     * did not rate (folders without AI, not rated yet). Only for list pages;
     * not part of scope(), which "mark all as read" and the counters share.
     *
     * @param  Builder<UserEntry>  $query
     * @return Builder<UserEntry>
     */
    public function important(Builder $query, int $minRelevance): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->whereNull('user_entries.relevance')
            ->orWhere('user_entries.relevance', '>=', $minRelevance));
    }

    /**
     * One page in (published_at, entry_id) order, with list columns of the entry and its feed loaded.
     *
     * @param  Builder<UserEntry>  $query
     * @return array{entries: Collection<int, UserEntry>, next_cursor: string|null}
     */
    public function page(Builder $query, bool $oldestFirst, ?EntryCursor $cursor, int $limit): array
    {
        $direction = $oldestFirst ? 'asc' : 'desc';

        if ($cursor !== null) {
            $query->whereRaw(
                '(user_entries.published_at, user_entries.entry_id) '.($oldestFirst ? '>' : '<').' (?, ?)',
                [$cursor->publishedAt, $cursor->entryId],
            );
        }

        $entries = $query
            ->orderBy('user_entries.published_at', $direction)
            ->orderBy('user_entries.entry_id', $direction)
            ->limit($limit + 1)
            ->withTagIds()
            ->with(['entry' => fn ($q) => $q->select(self::LIST_COLUMNS)->with('feed:id,title,url')])
            ->get();

        $nextCursor = null;

        if ($entries->count() > $limit) {
            $entries = $entries->take($limit);
            /** @var UserEntry $last */
            $last = $entries->last();
            $nextCursor = (new EntryCursor($last->published_at->toImmutable(), $last->entry_id))->encode();
        }

        return ['entries' => $entries, 'next_cursor' => $nextCursor];
    }

    /**
     * Highest delivery id right now. "Mark all as read" sent with this value
     * leaves entries alone that arrived after the client loaded its list.
     */
    public function highWaterMark(): int
    {
        return (int) DB::table('user_entries')->max('id');
    }
}
