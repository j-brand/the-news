<?php

namespace App\Services\Cinema;

use App\Models\Movie;
use Illuminate\Support\Facades\DB;

/**
 * Stores the German releases from Wikidata and looks for trailers of films
 * the cinema does not show.
 */
class ReleaseUpdater
{
    /** Trailers per run: one slow request each, the queue has a single worker. */
    public const int TRAILERS_PER_RUN = 20;

    private const int TRAILER_RETRY_DAYS = 7;

    public function __construct(
        private readonly WikidataReleases $releases,
        private readonly KinoCheckTrailers $trailers,
        private readonly MovieMatcher $matcher,
        private readonly CinemaSettings $cinema,
    ) {}

    /**
     * @throws CinemaException
     */
    public function refresh(): void
    {
        $from = $this->cinema->firstDay();
        $to = $this->cinema->lastDay();
        $releases = $this->releases->between($from, $to);

        DB::transaction(function () use ($releases, $from, $to): void {
            foreach ($releases as $release) {
                Movie::query()->firstOrNew(['wikidata_id' => $release['wikidata_id']])->fill($release)->save();
            }

            // Postponed without a new date, or to a day outside of the window.
            Movie::query()
                ->whereNotNull('wikidata_id')
                ->whereBetween('release_date', [$from, $to])
                ->whereNotIn('wikidata_id', array_column($releases, 'wikidata_id'))
                ->update(['release_date' => null, 'updated_at' => now()]);
        });

        $this->matcher->assignOpen();
        $this->cinema->markUpdated(CinemaSettings::RELEASES);
    }

    /**
     * Looks up the next trailers; stops when KinoCheck does not answer.
     *
     * @return bool whether films are left for another run
     *
     * @throws CinemaException
     */
    public function refreshTrailers(): bool
    {
        $movies = Movie::query()
            ->whereNotNull('tmdb_id')
            ->whereNull('trailer')
            ->where('release_date', '>=', $this->cinema->firstDay())
            ->where(fn ($query) => $query
                ->whereNull('trailer_checked_at')
                ->orWhere('trailer_checked_at', '<', now()->subDays(self::TRAILER_RETRY_DAYS)))
            ->whereDoesntHave('cinemaFilms', fn ($films) => $films->whereRaw('jsonb_array_length(trailers) > 0'))
            ->orderBy('release_date')
            ->orderBy('id')
            ->limit(self::TRAILERS_PER_RUN + 1)
            ->get();

        foreach ($movies->take(self::TRAILERS_PER_RUN) as $movie) {
            // Before asking: a film that always fails must not hold up the ones after it.
            $movie->update(['trailer_checked_at' => now()]);
            $movie->update(['trailer' => $this->trailers->find((string) $movie->tmdb_id)]);
        }

        return $movies->count() > self::TRAILERS_PER_RUN;
    }
}
