<?php

namespace App\Jobs;

use App\Models\Entry;
use App\Models\User;
use App\Notifications\EntriesMatched;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Sends one (bundled) notification for entries that matched rules in one
 * fetch. `entry_notifications` makes sure no entry is announced twice per
 * channel, also when the job is retried after a partial failure.
 */
class SendEntryNotifications implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 300];

    /**
     * @param  'webpush'|'telegram'|string  $channel
     * @param  list<int>  $entryIds
     */
    public function __construct(
        public readonly int $userId,
        public readonly string $channel,
        public readonly array $entryIds,
    ) {
        $this->onQueue('notifications');
    }

    public function handle(): void
    {
        $user = User::find($this->userId);

        if ($user === null || ! $user->canReceive($this->channel)) {
            return;
        }

        // Claim and send in one transaction: a failed send releases the claim for the retry.
        DB::transaction(function () use ($user): void {
            $claimed = array_map(
                fn (stdClass $row): int => (int) $row->entry_id,
                DB::select(
                    'INSERT INTO entry_notifications (user_id, entry_id, channel, sent_at)
                    SELECT ?, id, ?, now() FROM entries WHERE id = ANY(?::bigint[])
                    ON CONFLICT DO NOTHING RETURNING entry_id',
                    [$user->id, $this->channel, '{'.implode(',', $this->entryIds).'}'],
                ),
            );

            if ($claimed === []) {
                return;
            }

            $entries = Entry::query()
                ->with('feed:id,title,url')
                ->whereIn('id', $claimed)
                ->latest('published_at')
                ->get();

            $user->notify(new EntriesMatched($entries, $this->channel));
        });
    }
}
