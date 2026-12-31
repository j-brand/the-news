<?php

namespace App\Services\Cinema;

use App\Models\CinemaFilm;
use App\Models\Movie;
use App\Models\MovieWatch;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Finds the movie a film of the cinema belongs to: one from Wikidata, else one
 * another version of it already created, else a new one.
 *
 * The title alone never decides, a wrong match would show foreign times. In
 * doubt the film stays on its own, with the cinema's data.
 */
class MovieMatcher
{
    /** Minutes two sources may differ in the running time. */
    private const int RUNTIME_TOLERANCE = 3;

    /** Days between the German release and the first day at the cinema. */
    private const int START_TOLERANCE = 7;

    /**
     * Gives a new film a movie, or an existing one a better one.
     */
    public function assign(CinemaFilm $film): void
    {
        DB::transaction(function () use ($film): void {
            $current = $film->exists ? Movie::query()->find($film->movie_id) : null;

            // A match with Wikidata stays, also when details change later.
            if ($current?->wikidata_id !== null) {
                $film->save();

                return;
            }

            $match = $this->best($film, $current) ?? $current ?? Movie::create(['title' => $film->title]);
            $film->movie()->associate($match)->save();

            if ($current !== null && $current->isNot($match)) {
                $this->retire($current, $match);
            }
        });
    }

    /**
     * After new releases or details: films that are still on their own.
     */
    public function assignOpen(): void
    {
        CinemaFilm::query()
            ->whereHas('movie', fn ($movie) => $movie->whereNull('wikidata_id'))
            ->orderBy('id')
            ->get()
            ->each($this->assign(...));
    }

    /**
     * Whether two titles are the same but for additions like "- Best of Cinema".
     */
    public static function sameTitle(string $title, string $other): bool
    {
        $titles = self::titles($title);
        $others = self::titles($other);

        return $titles['full'] === $others['full']
            || array_intersect($titles['full'], $others['parts']) !== []
            || array_intersect($titles['parts'], $others['full']) !== [];
    }

    private function best(CinemaFilm $film, ?Movie $current): ?Movie
    {
        /** @var Collection<int, Movie> $movies */
        $movies = Movie::query()
            ->with('cinemaFilms')
            ->where(fn ($query) => $query->whereNotNull('wikidata_id')->orWhereHas('cinemaFilms'))
            ->when($current, fn ($query) => $query->whereKeyNot($current->id))
            // Wikidata first; among the cinema's own the oldest, so two never swap.
            ->orderByRaw('wikidata_id IS NULL')
            ->orderBy('id')
            ->get();

        return $movies->first(fn (Movie $movie): bool => ($movie->wikidata_id !== null || $current === null || $movie->id < $current->id)
            && $this->matches($film, $movie));
    }

    private function matches(CinemaFilm $film, Movie $movie): bool
    {
        // A movie only the cinema knows is described by its other versions.
        foreach ($movie->wikidata_id !== null ? [$movie] : $movie->cinemaFilms as $other) {
            if ($this->sameFilm($film, $other)) {
                return true;
            }
        }

        return false;
    }

    private function sameFilm(CinemaFilm $film, Movie|CinemaFilm $other): bool
    {
        $titles = self::titles($film->title, $film->original_title);
        $otherTitles = self::titles($other->title, $other->original_title);
        $equal = array_intersect($titles['full'], $otherTitles['full']) !== [];
        // "Carrie - Best of Cinema" and "Carrie": one title begins the other.
        $partly = array_intersect($titles['full'], $otherTitles['parts']) !== []
            || array_intersect($titles['parts'], $otherTitles['full']) !== [];

        if (! $equal && ! $partly) {
            return false;
        }

        $directors = array_map(self::normalize(...), $film->directors);
        $otherDirectors = array_map(self::normalize(...), $other->directors);

        if ($directors !== [] && $otherDirectors !== []) {
            return array_intersect($directors, $otherDirectors) !== [];
        }

        $otherStart = $other instanceof Movie ? $other->release_date : $other->starts_on;

        if ($film->starts_on !== null && $otherStart !== null
            && abs(strtotime($film->starts_on) - strtotime($otherStart)) <= self::START_TOLERANCE * 86400) {
            return true;
        }

        return $equal && $film->runtime_min !== null && $other->runtime_min !== null
            && abs($film->runtime_min - $other->runtime_min) <= self::RUNTIME_TOLERANCE;
    }

    /**
     * Comparable titles: complete, and what is before each dash
     * ("Angry Birds 3 - Der Film", "Manhunter - Roter Drache - Best of Cinema").
     *
     * @return array{full: list<string>, parts: list<string>}
     */
    private static function titles(?string ...$titles): array
    {
        $full = [];
        $parts = [];

        foreach (array_filter($titles) as $title) {
            // "(spanische OV mit dt. UT)"
            $title = (string) preg_replace('/\([^)]*\)/u', ' ', $title);
            $full[] = self::normalize($title);
            $pieces = preg_split('/\s+[-–—]\s+/u', $title) ?: [];

            for ($count = count($pieces) - 1; $count > 0; $count--) {
                $parts[] = self::normalize(implode(' ', array_slice($pieces, 0, $count)));
            }
        }

        $clean = fn (array $list): array => array_values(array_unique(array_filter($list, fn (string $title): bool => $title !== '')));

        return ['full' => $clean($full), 'parts' => $clean($parts)];
    }

    private static function normalize(string $text): string
    {
        // Other scripts have no ASCII form: compared as they are.
        $ascii = Str::ascii($text);

        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower(trim($ascii) !== '' ? $ascii : $text)));
    }

    /**
     * Moves the watches of a movie that has no films any more, then deletes it.
     */
    private function retire(Movie $old, Movie $new): void
    {
        if ($old->wikidata_id !== null || $old->cinemaFilms()->exists()) {
            return;
        }

        foreach ($old->watches()->get() as $watch) {
            $existing = MovieWatch::query()->where('user_id', $watch->user_id)->where('movie_id', $new->id)->first();

            if ($existing !== null && $existing->changed_at->greaterThanOrEqualTo($watch->changed_at)) {
                continue;
            }

            $existing?->delete();
            $watch->movie()->associate($new)->save();
        }

        $old->delete();
    }
}
