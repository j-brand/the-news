<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('maintenance:prune')]
#[Description('Delete old fetch logs, sync bookkeeping, the notification log, AI usage, unused stories and old briefings')]
class PruneMaintenanceData extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $days = (array) config('thenews.maintenance');

        $deleted = [
            'feed_fetch_logs' => DB::table('feed_fetch_logs')->where('started_at', '<', now()->subDays((int) $days['fetch_logs_days']))->delete(),
            'sync_mutations' => DB::table('sync_mutations')->where('applied_at', '<', now()->subDays((int) $days['sync_days']))->delete(),
            'sync_tombstones' => DB::table('sync_tombstones')->where('created_at', '<', now()->subDays((int) $days['sync_days']))->delete(),
            'entry_notifications' => DB::table('entry_notifications')->where('sent_at', '<', now()->subDays((int) $days['notifications_days']))->delete(),
            'ai_usages' => DB::table('ai_usages')->where('created_at', '<', now()->subMonths(13))->delete(),
            'digests' => DB::table('digests')->where('created_at', '<', now()->subDays(30))->delete(),
            // Stories nothing points to any more (their articles were purged).
            'stories' => DB::table('stories')
                ->where('last_entry_at', '<', now()->subDays(30))
                ->whereNotExists(fn ($query) => $query->select(DB::raw(1))->from('user_entries')->whereColumn('user_entries.story_id', 'stories.id'))
                ->delete(),
        ];

        foreach ($deleted as $table => $count) {
            $this->components->twoColumnDetail($table, (string) $count);
        }

        return self::SUCCESS;
    }
}
