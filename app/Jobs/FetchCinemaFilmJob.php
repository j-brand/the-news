<?php

namespace App\Jobs;

use App\Models\CinemaFilm;
use App\Services\Cinema\CinemaException;
use App\Services\Cinema\ProgramUpdater;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Reads the page of one film (cast, trailers, full text) and looks for its
 * movie again with what it learned.
 */
class FetchCinemaFilmJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 100;

    public int $uniqueFor = 3600;

    public function __construct(public readonly int $cinemaFilmId) {}

    public function uniqueId(): string
    {
        return (string) $this->cinemaFilmId;
    }

    public function handle(ProgramUpdater $updater): void
    {
        $film = CinemaFilm::query()->find($this->cinemaFilmId);

        if ($film === null) {
            return;
        }

        try {
            $updater->refreshDetails($film);
        } catch (CinemaException $e) {
            Log::warning("Cinema film: {$e->getMessage()}");
        }
    }
}
