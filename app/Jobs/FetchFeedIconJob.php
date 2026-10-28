<?php

namespace App\Jobs;

use App\Models\Feed;
use App\Services\Feeds\FaviconFinder;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Looks for a favicon of a feed that has no icon (see FaviconFinder).
 */
class FetchFeedIconJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public readonly int $feedId) {}

    public function uniqueId(): string
    {
        return (string) $this->feedId;
    }

    public function handle(FaviconFinder $finder): void
    {
        $feed = Feed::find($this->feedId);

        if ($feed === null || $feed->icon_url !== null) {
            return;
        }

        $feed->forceFill([
            'icon_url' => $finder->find($feed),
            'icon_checked_at' => now(),
        ])->save();
    }
}
