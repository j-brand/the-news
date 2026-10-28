<?php

namespace App\Services\Search;

use App\Models\SavedSearch;
use Illuminate\Support\Facades\DB;

/**
 * Keeps the precomputed matches of saved searches (`saved_search_entries`) up
 * to date: for new entries on ingest, for entries whose text changed, and for
 * all entries of a user when a search query changes.
 */
class SavedSearchMatcher
{
    /** Query plus the optional feed, folder and age limits of the search. */
    private const string MATCHES = "entries.search_vector @@ websearch_to_tsquery('de_unaccent', saved_searches.query)
        AND (saved_searches.feed_id IS NULL OR user_entries.feed_id = saved_searches.feed_id)
        AND (saved_searches.folder_id IS NULL OR user_entries.feed_id IN (
            SELECT subscriptions.feed_id FROM subscriptions
            WHERE subscriptions.user_id = saved_searches.user_id AND subscriptions.folder_id = saved_searches.folder_id))
        AND (saved_searches.max_age_days IS NULL
            OR user_entries.published_at > now() - make_interval(days => saved_searches.max_age_days))";

    /**
     * Entries just delivered to their subscribers (call inside the ingest transaction).
     *
     * @param  list<int>  $entryIds
     */
    public function matchEntries(array $entryIds): void
    {
        if ($entryIds === []) {
            return;
        }

        DB::statement(
            'INSERT INTO saved_search_entries (saved_search_id, entry_id, user_id, created_at)
            SELECT saved_searches.id, user_entries.entry_id, user_entries.user_id, now()
            FROM saved_searches
            JOIN user_entries ON user_entries.user_id = saved_searches.user_id
            JOIN entries ON entries.id = user_entries.entry_id
            WHERE user_entries.entry_id = ANY(?::bigint[]) AND NOT user_entries.is_hidden AND '.self::MATCHES.'
            ON CONFLICT DO NOTHING',
            ['{'.implode(',', $entryIds).'}'],
        );
    }

    /**
     * The searchable text of these entries changed (e.g. full text loaded).
     *
     * @param  list<int>  $entryIds
     */
    public function rematchEntries(array $entryIds): void
    {
        DB::table('saved_search_entries')->whereIn('entry_id', $entryIds)->delete();
        $this->matchEntries($entryIds);
    }

    /**
     * Recomputes all matches of a search. Entries that joined or left get a
     * new txid, so offline clients learn about it with their next sync.
     */
    public function rebuild(SavedSearch $search): void
    {
        DB::transaction(function () use ($search): void {
            $matches = DB::table('saved_search_entries')->where('saved_search_id', $search->id);
            $before = $matches->clone()->pluck('entry_id');
            $matches->clone()->delete();

            DB::statement(
                'INSERT INTO saved_search_entries (saved_search_id, entry_id, user_id, created_at)
                SELECT saved_searches.id, user_entries.entry_id, user_entries.user_id, now()
                FROM saved_searches
                JOIN user_entries ON user_entries.user_id = saved_searches.user_id
                JOIN entries ON entries.id = user_entries.entry_id
                WHERE saved_searches.id = ? AND NOT user_entries.is_hidden AND '.self::MATCHES.'
                ON CONFLICT DO NOTHING',
                [$search->id],
            );

            $touched = $before->merge($matches->clone()->pluck('entry_id'))->unique();

            foreach ($touched->chunk(1000) as $chunk) {
                // A no-op update still fires the txid trigger.
                DB::table('user_entries')
                    ->where('user_id', $search->user_id)
                    ->whereIn('entry_id', $chunk->all())
                    ->update(['content_rev' => DB::raw('content_rev')]);
            }
        });
    }
}
