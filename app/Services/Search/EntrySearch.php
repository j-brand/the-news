<?php

namespace App\Services\Search;

use App\Models\User;
use App\Models\UserEntry;
use App\Services\Reader\EntryQuery;
use Illuminate\Database\Eloquent\Collection;

/**
 * Full-text search over everything delivered to a user (online only).
 * Web-search syntax: words, "phrases", OR, -exclusions; German stemming,
 * accent-insensitive (`de_unaccent`). Ranked by relevance, then recency.
 */
class EntrySearch
{
    /**
     * @return array{entries: Collection<int, UserEntry>, next_page: int|null}
     */
    public function search(User $user, string $query, int $page, int $perPage, SearchFilters $filters = new SearchFilters): array
    {
        $tsQuery = "websearch_to_tsquery('de_unaccent', ?)";

        $entries = UserEntry::query()
            ->select('user_entries.*')
            ->join('entries', 'entries.id', '=', 'user_entries.entry_id')
            ->where('user_entries.user_id', $user->id)
            ->where('user_entries.is_hidden', false)
            ->whereRaw("entries.search_vector @@ {$tsQuery}", [$query])
            ->when($filters->feedId !== null, fn ($q) => $q->where('user_entries.feed_id', $filters->feedId))
            ->when($filters->folderId !== null, fn ($q) => $q->whereIn(
                'user_entries.feed_id',
                $user->subscriptions()->where('folder_id', $filters->folderId)->select('feed_id'),
            ))
            ->when($filters->maxAgeDays !== null, fn ($q) => $q->where(
                'user_entries.published_at',
                '>',
                now()->subDays((int) $filters->maxAgeDays),
            ))
            ->orderByRaw("ts_rank_cd(entries.search_vector, {$tsQuery}) DESC", [$query])
            ->orderByDesc('user_entries.published_at')
            ->orderByDesc('user_entries.entry_id')
            ->offset(($page - 1) * $perPage)
            ->limit($perPage + 1)
            ->withTagIds()
            ->with(['entry' => fn ($q) => $q->select(EntryQuery::LIST_COLUMNS)->with('feed:id,title,url')])
            ->get();

        $hasMore = $entries->count() > $perPage;

        return [
            'entries' => $entries->take($perPage),
            'next_page' => $hasMore ? $page + 1 : null,
        ];
    }
}
