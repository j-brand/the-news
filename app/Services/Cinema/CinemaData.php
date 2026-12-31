<?php

namespace App\Services\Cinema;

use App\Models\CinemaFilm;
use App\Models\Movie;
use App\Models\MovieWatch;
use App\Models\Screening;
use App\Models\User;
use App\Services\Images\ImageProxy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The cinema section as the reader shows it, complete in one piece: it is
 * small and has to work offline. The bootstrap carries only a revision, the
 * reader fetches the rest when that changes.
 */
class CinemaData
{
    public function __construct(
        private readonly CinemaSettings $cinema,
        private readonly ImageProxy $images,
    ) {}

    /**
     * @return array{rev: string, name: string, timezone: string, tmdb: bool, updated_at: string|null}|null null: turned off
     */
    public function summary(User $user): ?array
    {
        if (! $this->cinema->enabled()) {
            return null;
        }

        return [
            'rev' => $this->revision($user),
            'name' => $this->cinema->name(),
            'timezone' => $this->cinema->now()->getTimezone()->getName(),
            // Its terms ask for logo and notice.
            'tmdb' => $this->cinema->usesTmdb(),
            'updated_at' => $this->cinema->updatedAt(CinemaSettings::PROGRAM)?->toIso8601ZuluString(),
        ];
    }

    /**
     * @return array{rev: string, movies: list<array<string, mixed>>}
     */
    public function for(User $user): array
    {
        // Before reading: a change in between then leads to another fetch, not to a missed one.
        $revision = $this->revision($user);
        $watched = MovieWatch::query()->where('user_id', $user->id)->where('is_watched', true)->pluck('movie_id');
        $firstDay = $this->cinema->firstDay();
        $today = $this->cinema->now()->startOfDay()->utc();

        $movies = Movie::query()
            ->where(fn (Builder $query) => $query
                ->whereBetween('release_date', [$firstDay, $this->cinema->lastDay()])
                ->orWhereIn('id', $watched)
                ->orWhereHas('cinemaFilms', fn (Builder $films) => $films
                    ->where('starts_on', '>=', $firstDay)
                    ->orWhereHas('screenings', fn (Builder $screenings) => $screenings->where('starts_at', '>=', $today))))
            ->with(['cinemaFilms' => fn ($films) => $films->orderBy('id'), 'cinemaFilms.screenings' => fn ($screenings) => $screenings
                ->where('starts_at', '>=', $today)
                ->orderBy('starts_at')])
            ->orderBy('id')
            ->get();

        return [
            'rev' => $revision,
            'movies' => array_values($movies->map(fn (Movie $movie): array => $this->movie($movie, $watched->contains($movie->id)))->all()),
        ];
    }

    /**
     * Changes with everything `for()` returns, also when a new day begins.
     */
    private function revision(User $user): string
    {
        $state = DB::selectOne(<<<'SQL'
            SELECT
                (SELECT concat(count(*), '/', max(updated_at)) FROM movies) AS movies,
                (SELECT concat(count(*), '/', max(updated_at)) FROM cinema_films) AS films,
                (SELECT concat(count(*), '/', max(updated_at), '/', max(id)) FROM screenings) AS screenings,
                (SELECT string_agg(movie_id::text, ',' ORDER BY movie_id) FROM movie_watches WHERE user_id = ? AND is_watched) AS watches
            SQL, [$user->id]);

        return substr(hash('sha256', implode('|', [...(array) $state, $this->cinema->url(), $this->cinema->usesTmdb(), $this->cinema->now()->toDateString()])), 0, 16);
    }

    /**
     * Release dates come from Wikidata, everything else rather from the cinema,
     * there from the German version.
     *
     * @return array<string, mixed>
     */
    private function movie(Movie $movie, bool $isWatched): array
    {
        /** @var Collection<int, CinemaFilm> $films */
        $films = $movie->cinemaFilms->sortBy(fn (CinemaFilm $film): bool => $film->screenings->contains(fn (Screening $screening): bool => $screening->version !== null))->values();
        $first = fn (string $attribute): mixed => $films->pluck($attribute)->first(fn (mixed $value): bool => $value !== null && $value !== []);
        $trailers = $first('trailers') ?? array_filter([$movie->trailer]);

        return [
            'id' => $movie->id,
            'title' => $movie->displayTitle(),
            'original_title' => $movie->original_title ?? $first('original_title'),
            'starts_on' => $movie->startsOn(),
            'release_date' => $movie->release_date,
            'cinema_from' => $films->pluck('starts_on')->filter()->min(),
            'runtime_min' => $first('runtime_min') ?? $movie->runtime_min,
            'fsk' => $first('fsk') ?? $movie->fsk,
            'summary' => $first('description') ?? ($this->cinema->usesTmdb() ? $movie->tmdb_overview : null) ?? $movie->summary,
            'directors' => $first('directors') ?? $movie->directors,
            'cast' => $first('cast') ?? $movie->cast,
            'trailers' => array_values($trailers),
            'poster_url' => $this->images->urlOrNull($first('poster_url') ?? ($this->cinema->usesTmdb() ? MoviePosters::imageUrl($movie->tmdb_poster) : null)),
            'cinema_url' => $first('url'),
            'is_watched' => $isWatched,
            'screenings' => $films->flatMap(fn (CinemaFilm $film) => $film->screenings)
                ->sortBy('starts_at')
                ->map(fn (Screening $screening): array => [
                    'id' => $screening->id,
                    'starts_at' => $screening->starts_at->toIso8601ZuluString(),
                    'ends_at' => $screening->ends_at?->toIso8601ZuluString(),
                    'format' => $screening->format,
                    'version' => $screening->version,
                    'ticket_url' => $screening->ticket_url,
                ])
                ->values()
                ->all(),
        ];
    }
}
