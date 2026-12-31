<?php

namespace App\Jobs;

use App\Services\Cinema\CinemaException;
use App\Services\Cinema\ReleaseUpdater;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * German film releases from Wikidata (one request), then their trailers and posters.
 */
class RefreshReleasesJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public int $uniqueFor = 3600;

    public function handle(ReleaseUpdater $updater): void
    {
        try {
            $updater->refresh();
        } catch (CinemaException $e) {
            Log::warning("Film releases: {$e->getMessage()}");
        }

        FetchTrailersJob::dispatch();
        FetchPostersJob::dispatch();
    }
}
