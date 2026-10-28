<?php

namespace App\Jobs;

use App\Models\Feed;
use App\Services\Feeds\FeedRefresher;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class FetchFeedJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Above the longest HTTP chain (redirect hops × connect + read timeout). */
    public int $timeout = 180;

    /** Long enough to outlast a backed-up queue; released when the job finishes anyway. */
    public int $uniqueFor = 900;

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

        // Skips duplicates queued while the queue was backed up ("fetch now" sets next_check_at to now).
        if ($feed === null || $feed->disabled_at !== null || $feed->next_check_at?->isFuture()) {
            return;
        }

        $refresher->refresh($feed);
    }

    /**
     * Timeout or a crash in the failure handling itself: still back off.
     */
    public function failed(?Throwable $exception): void
    {
        $feed = Feed::find($this->feedId);

        if ($feed !== null) {
            app(FeedRefresher::class)->recordCrash($feed, $exception?->getMessage() ?? 'Job failed');
        }
    }
}
