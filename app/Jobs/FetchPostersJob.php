<?php

namespace App\Jobs;

use App\Services\Cinema\CinemaException;
use App\Services\Cinema\MoviePosters;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Looks up the posters of a few films; the rest follows in another job, so
 * that other work gets its turn. Does nothing without a TMDB key.
 */
class FetchPostersJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    // MoviePosters::FILMS_PER_RUN requests of 8 s at most.
    public int $timeout = 200;

    public int $uniqueFor = 3600;

    public function handle(MoviePosters $posters): void
    {
        try {
            if ($posters->refresh()) {
                self::dispatch()->delay(now()->addMinute());
            }
        } catch (CinemaException $e) {
            Log::warning("Posters: {$e->getMessage()}");
        }
    }
}
