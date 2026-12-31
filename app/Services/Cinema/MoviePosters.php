<?php

namespace App\Services\Cinema;

use App\Models\Movie;
use Illuminate\Database\Eloquent\Builder;

/**
 * Posters and German descriptions from TMDB for films the cinema has none of.
 *
 * Its terms allow keeping the data for six months and forbid using it together
 * with AI: nothing of it may go to Claude.
 */
class MoviePosters
{
    /** Well below the six months of the terms; read again long before. */
    public const int KEEP_DAYS = 150;

    /** Films per run: the queue has a single worker. */
    public const int FILMS_PER_RUN = 20;

    private const string IMAGES = 'https://image.tmdb.org/t/p/w500';

    private const int REFRESH_DAYS = 30;

    /** Posters appear some time before the release. */
    private const int RETRY_DAYS = 7;

    private const int TIMEOUT = 8;

    public function __construct(
        private readonly SourceClient $client,
        private readonly CinemaSettings $cinema,
    ) {}

    /**
     * Looks up the next films; stops when TMDB does not answer.
     *
     * @return bool whether films are left for another run
     *
     * @throws CinemaException
     */
    public function refresh(): bool
    {
        if (! $this->cinema->usesTmdb()) {
            return false;
        }

        $movies = Movie::query()
            ->whereNotNull('wikidata_id')
            ->where(fn (Builder $query) => $query
                ->where('release_date', '>=', $this->cinema->firstDay())
                ->orWhereHas('watches', fn (Builder $watches) => $watches->where('is_watched', true)))
            ->whereDoesntHave('cinemaFilms', fn (Builder $films) => $films->whereNotNull('poster_url'))
            ->where(fn (Builder $query) => $query
                ->whereNull('tmdb_checked_at')
                ->orWhere('tmdb_checked_at', '<', now()->subDays(self::REFRESH_DAYS))
                ->orWhere(fn (Builder $missing) => $missing
                    ->whereNull('tmdb_poster')
                    ->where('tmdb_checked_at', '<', now()->subDays(self::RETRY_DAYS))))
            ->orderByRaw('tmdb_checked_at NULLS FIRST')
            ->orderBy('release_date')
            ->orderBy('id')
            ->limit(self::FILMS_PER_RUN + 1)
            ->get();

        foreach ($movies->take(self::FILMS_PER_RUN) as $movie) {
            $found = $this->find($movie);
            $movie->update([
                'tmdb_poster' => self::path($found['poster_path'] ?? null),
                'tmdb_overview' => CinemaPageParser::text($found['overview'] ?? null, 5000),
                'tmdb_checked_at' => now(),
            ]);
        }

        return $movies->count() > self::FILMS_PER_RUN;
    }

    /**
     * Drops what is too old to keep, or everything once the key is gone.
     */
    public function forgetOutdated(): int
    {
        return Movie::query()
            ->whereNotNull('tmdb_checked_at')
            ->when($this->cinema->usesTmdb(), fn (Builder $query) => $query->where('tmdb_checked_at', '<', now()->subDays(self::KEEP_DAYS)))
            ->update(['tmdb_poster' => null, 'tmdb_overview' => null, 'tmdb_checked_at' => null]);
    }

    public static function imageUrl(?string $path): ?string
    {
        return $path !== null ? self::IMAGES.$path : null;
    }

    public static function isImageUrl(string $url): bool
    {
        return str_starts_with($url, 'https://image.tmdb.org/');
    }

    /**
     * @return array<mixed> empty when TMDB does not know the film
     *
     * @throws CinemaException
     */
    private function find(Movie $movie): array
    {
        try {
            if ($movie->tmdb_id !== null) {
                return $this->request("movie/{$movie->tmdb_id}");
            }

            $results = $this->request("find/{$movie->wikidata_id}", ['external_source' => 'wikidata_id'])['movie_results'] ?? null;

            return is_array($results) && is_array($results[0] ?? null) ? $results[0] : [];
        } catch (CinemaException $e) {
            return $e->getCode() === 404 ? [] : throw $e;
        }
    }

    /**
     * @param  array<string, string>  $query
     * @return array<mixed>
     *
     * @throws CinemaException
     */
    private function request(string $path, array $query = []): array
    {
        return $this->client->json(
            config('thenews.cinema.tmdb_url')."/{$path}?".http_build_query([...$query, 'language' => 'de-DE', 'api_key' => $this->cinema->tmdbKey()]),
            timeout: self::TIMEOUT,
        );
    }

    private static function path(mixed $path): ?string
    {
        return is_string($path) && preg_match('#^/[\w-]{1,90}\.(?:jpg|png|webp)$#D', $path) === 1 ? $path : null;
    }
}
