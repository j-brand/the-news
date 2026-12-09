<?php

namespace App\Services\Retention;

use App\Support\Postgres;
use Illuminate\Support\Facades\DB;

/**
 * Marks unread articles as read once they are past their expiry, so news
 * folders do not pile up.
 *
 * The expiry of a subscription wins over its folder's, which wins over the
 * user's default (`settings.expire_hours`); 0 means never, no value means off.
 * Starred, read-later and hidden rows are left alone.
 *
 * The clock starts when the row reached the user (`created_at`: backfilled
 * old items get the time of subscribing, a re-subscription keeps the old
 * rows) or when it was last marked unread, so marking an article unread
 * gives it a fresh period. The update moves the txid, so offline clients
 * pick up the read state with their next sync.
 */
class EntryExpirer
{
    private const CHUNK = 500;

    private const ROWS_PER_UPDATE = 1000;

    /**
     * @return int rows marked as read
     */
    public function expire(): int
    {
        $now = now();
        $marked = 0;

        foreach ($this->feedsByExpiry() as $group) {
            foreach (array_chunk($group['feed_ids'], self::CHUNK) as $feedIds) {
                // Small updates: the first run after turning expiry on may hit many rows.
                do {
                    $due = DB::table('user_entries')
                        ->select('id')
                        ->where('user_id', $group['user_id'])
                        ->whereIn('feed_id', $feedIds)
                        ->where('is_read', false)
                        ->where('is_hidden', false)
                        ->where('is_starred', false)
                        ->where('is_read_later', false)
                        ->whereRaw(
                            'greatest(created_at, coalesce(read_changed_at, created_at)) < ?',
                            [Postgres::timestamp($now->copy()->subHours($group['hours']))],
                        )
                        ->limit(self::ROWS_PER_UPDATE);

                    $count = DB::table('user_entries')
                        ->whereIn('id', $due)
                        ->update(['is_read' => true, 'read_changed_at' => Postgres::timestamp($now)]);
                    $marked += $count;
                } while ($count === self::ROWS_PER_UPDATE);
            }
        }

        return $marked;
    }

    /**
     * Subscriptions with an effective expiry, grouped by user and hours.
     *
     * @return list<array{user_id: int, hours: int, feed_ids: list<int>}>
     */
    private function feedsByExpiry(): array
    {
        $rows = DB::select(<<<'SQL'
            SELECT subscriptions.user_id, subscriptions.feed_id,
                   COALESCE(
                       subscriptions.expire_hours,
                       folders.expire_hours,
                       CASE WHEN users.settings->>'expire_hours' ~ '^[0-9]+$'
                            THEN (users.settings->>'expire_hours')::int END
                   ) AS hours
            FROM subscriptions
            JOIN users ON users.id = subscriptions.user_id
            LEFT JOIN folders ON folders.id = subscriptions.folder_id
        SQL);

        $groups = [];

        foreach ($rows as $row) {
            $hours = $row->hours === null ? 0 : (int) $row->hours;

            if ($hours <= 0) {
                continue;
            }

            $key = "{$row->user_id}:{$hours}";
            $groups[$key] ??= ['user_id' => (int) $row->user_id, 'hours' => $hours, 'feed_ids' => []];
            $groups[$key]['feed_ids'][] = (int) $row->feed_id;
        }

        return array_values($groups);
    }
}
