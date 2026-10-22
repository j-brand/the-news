<?php

namespace App\Jobs;

use App\Models\Feed;
use App\Services\Feeds\FeedRefresher;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class FetchFeedJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    /** Keep the lock a bit longer than the timeout so a hung job can't be doubled. */
    public int $uniqueFor = 120;

    public function __construct(public readonly int $feedId)
    {
        $this->onQueue('fetch');
    }

    public function uniqueId(): string
    {
        return (string) $this->feedId;
    }

    public function handle(FeedRefresher $refresher): void
    {
        $feed = Feed::find($this->feedId);

        if ($feed !== null && $feed->disabled_at === null) {
            $refresher->refresh($feed);
        }
    }
}
