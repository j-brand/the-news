<?php

namespace App\Console\Commands;

use App\Jobs\FetchFeedJob;
use App\Models\Feed;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('feeds:dispatch-due {--limit=500 : Maximum number of feeds per run}')]
#[Description('Queue a fetch for every feed whose next check is due')]
class DispatchDueFeeds extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $ids = Feed::query()
            ->due()
            ->orderByRaw('next_check_at NULLS FIRST')
            ->limit((int) $this->option('limit'))
            ->pluck('id');

        // ShouldBeUnique drops duplicates while a fetch is still queued or running.
        $ids->each(fn (int $id) => FetchFeedJob::dispatch($id));

        $this->components->info("Queued {$ids->count()} feed(s).");

        return self::SUCCESS;
    }
}
