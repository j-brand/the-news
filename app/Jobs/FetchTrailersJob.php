<?php

namespace App\Jobs;

use App\Services\Cinema\CinemaException;
use App\Services\Cinema\ReleaseUpdater;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Looks for the trailers of a few films; the rest follows in another job, so
 * that other work gets its turn.
 */
class FetchTrailersJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    // ReleaseUpdater::TRAILERS_PER_RUN requests of 8 s at most.
    public int $timeout = 200;

    public int $uniqueFor = 3600;

    public function handle(ReleaseUpdater $updater): void
    {
        try {
            if ($updater->refreshTrailers()) {
                self::dispatch()->delay(now()->addMinute());
            }
        } catch (CinemaException $e) {
            Log::warning("Trailers: {$e->getMessage()}");
        }
    }
}
