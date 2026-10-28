<?php

namespace App\Services\Retention;

use Illuminate\Support\Facades\DB;

/**
 * Deletes what is past its retention.
 *
 * 1. A user's rows go when older than the retention of their subscription,
 *    else the user's default, else the app default. Starred, read-later and
 *    tagged rows are kept forever. (Offline clients learn about deletions
 *    from the tombstones the delete trigger writes.)
 * 2. Global entries go once nobody has them any more and they are older than
 *    the app default; younger ones stay for backfilling new subscribers. An
 *    entry the feed still lists (`last_seen_at`) stays, or an undated item
 *    would come back as new after the purge.
 *
 * So an entry lives as long as the longest retention among its subscribers.
 */
class EntryPurger
{
    /**
     * @return array{user_entries: int, entries: int}
     */
    public function purge(): array
    {
        $default = (int) config('thenews.entries.retention_days');

        $userEntries = DB::delete(<<<'SQL'
            DELETE FROM user_entries
            WHERE NOT is_starred
              AND NOT is_read_later
              AND NOT EXISTS (
                  SELECT 1 FROM entry_tag
                  WHERE entry_tag.user_id = user_entries.user_id AND entry_tag.entry_id = user_entries.entry_id
              )
              AND published_at < now() - make_interval(days => COALESCE(
                  (SELECT subscriptions.retention_days FROM subscriptions
                   WHERE subscriptions.user_id = user_entries.user_id AND subscriptions.feed_id = user_entries.feed_id),
                  (SELECT CASE WHEN users.settings->>'retention_days' ~ '^[0-9]+$'
                               THEN (users.settings->>'retention_days')::int END
                   FROM users WHERE users.id = user_entries.user_id),
                  ?
              ))
        SQL, [$default]);

        $entries = DB::delete(<<<'SQL'
            DELETE FROM entries
            WHERE greatest(published_at, coalesce(last_seen_at, published_at)) < now() - make_interval(days => ?)
              AND NOT EXISTS (SELECT 1 FROM user_entries WHERE user_entries.entry_id = entries.id)
        SQL, [$default]);

        return ['user_entries' => $userEntries, 'entries' => $entries];
    }
}
