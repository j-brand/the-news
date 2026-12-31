<?php

namespace App\Jobs;

use App\Services\Cinema\CinemaException;
use App\Services\Cinema\ProgramUpdater;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Reads the cinema's programme and preview, then queues the pages of new films
 * one by one, some seconds apart.
 */
class RefreshCinemaProgramJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    private const int SECONDS_APART = 5;

    public int $tries = 1;

    // Two pages, each with up to five redirects of 15 s at worst.
    public int $timeout = 200;

    public int $uniqueFor = 3600;

    public function handle(ProgramUpdater $updater): void
    {
        try {
            $updater->refresh();
        } catch (CinemaException $e) {
            // No failed job: the next run tries again, the administration points out a longer outage.
            Log::warning("Cinema programme: {$e->getMessage()}");
        }

        foreach ($updater->filmsWithoutDetails() as $i => $filmId) {
            FetchCinemaFilmJob::dispatch($filmId)->delay(now()->addSeconds($i * self::SECONDS_APART));
        }
    }
}
