<?php

namespace App\Services\Reader;

use App\Enums\EntryView;
use App\Models\User;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Counters for the reader's drawer. Folder and overall unread totals are
 * summed up by the client from the per-feed numbers.
 */
class UnreadCounter
{
    public function __construct(private readonly EntryQuery $entries) {}

    /**
     * @return array{unread: stdClass, saved_searches: stdClass, tags: stdClass, starred: int, read_later: int, my_feed: int}
     */
    public function counts(User $user): array
    {
        $unread = $this->entries->scope($user, EntryView::Unread)
            ->toBase()
            ->selectRaw('feed_id, count(*) as aggregate')
            ->groupBy('feed_id')
            ->pluck('aggregate', 'feed_id')
            ->map(fn (mixed $count): int => (int) $count)
            ->all();

        $unreadPerSearch = DB::table('saved_search_entries')
            ->join('user_entries', function (JoinClause $join): void {
                $join->on('user_entries.entry_id', '=', 'saved_search_entries.entry_id')
                    ->on('user_entries.user_id', '=', 'saved_search_entries.user_id');
            })
            ->join('saved_searches', 'saved_searches.id', '=', 'saved_search_entries.saved_search_id')
            ->where('saved_search_entries.user_id', $user->id)
            ->where(fn ($q) => $q->whereNull('saved_searches.max_age_days')
                ->orWhereRaw('user_entries.published_at > now() - make_interval(days => saved_searches.max_age_days)'))
            ->where('user_entries.is_read', false)
            ->where('user_entries.is_hidden', false)
            ->whereIn('user_entries.feed_id', $user->subscriptions()->select('feed_id'))
            ->groupBy('saved_search_entries.saved_search_id')
            ->selectRaw('saved_search_entries.saved_search_id, count(*) as aggregate')
            ->pluck('aggregate', 'saved_search_id')
            ->map(fn (mixed $count): int => (int) $count)
            ->all();

        // Tags are an archive: all visible entries count, read or not.
        $perTag = DB::table('entry_tag')
            ->join('user_entries', function (JoinClause $join): void {
                $join->on('user_entries.entry_id', '=', 'entry_tag.entry_id')
                    ->on('user_entries.user_id', '=', 'entry_tag.user_id');
            })
            ->where('entry_tag.user_id', $user->id)
            ->where('user_entries.is_hidden', false)
            ->groupBy('entry_tag.tag_id')
            ->selectRaw('entry_tag.tag_id, count(*) as aggregate')
            ->pluck('aggregate', 'tag_id')
            ->map(fn (mixed $count): int => (int) $count)
            ->all();

        return [
            // Feed id => count; an object even when empty, so JSON stays `{}`.
            'unread' => (object) $unread,
            'saved_searches' => (object) $unreadPerSearch,
            'tags' => (object) $perTag,
            'starred' => $this->entries->scope($user, EntryView::Starred)->count(),
            'read_later' => $this->entries->scope($user, EntryView::Later)->count(),
            'my_feed' => $this->entries->scope($user, EntryView::Unread, myFeed: true)->count(),
        ];
    }
}
