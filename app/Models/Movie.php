<?php

namespace App\Models;

use App\Services\Cinema\MovieMatcher;
use Database\Factories\MovieFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A film with its German release from Wikidata, or one that only the cinema
 * knows (without `wikidata_id`). What the cinema says is in CinemaFilm.
 *
 * @property int $id
 * @property string|null $wikidata_id
 * @property string|null $tmdb_id
 * @property string $title
 * @property string|null $original_title
 * @property string|null $summary
 * @property int|null $runtime_min
 * @property int|null $fsk
 * @property string|null $release_date Y-m-d, a day without time zone
 * @property list<string> $directors
 * @property list<string> $cast
 * @property string|null $trailer YouTube id
 * @property Carbon|null $trailer_checked_at
 * @property string|null $tmdb_poster path of the image at TMDB
 * @property string|null $tmdb_overview
 * @property Carbon|null $tmdb_checked_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'wikidata_id', 'tmdb_id', 'title', 'original_title', 'summary', 'runtime_min', 'fsk',
    'release_date', 'directors', 'cast', 'trailer', 'trailer_checked_at',
    'tmdb_poster', 'tmdb_overview', 'tmdb_checked_at',
])]
class Movie extends Model
{
    /** @use HasFactory<MovieFactory> */
    use HasFactory;

    /** @var array<string, mixed> */
    protected $attributes = ['directors' => '[]', 'cast' => '[]'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'directors' => 'array',
            'cast' => 'array',
            'trailer_checked_at' => 'datetime',
            'tmdb_checked_at' => 'datetime',
        ];
    }

    /**
     * Wikidata lacks some German titles: then the one the cinema uses.
     */
    public function displayTitle(): string
    {
        $titles = $this->cinemaFilms->pluck('title');

        return $titles->contains(fn (string $title): bool => MovieMatcher::sameTitle($title, $this->title))
            ? $this->title
            : ($titles->first() ?? $this->title);
    }

    /**
     * The day it starts (Y-m-d): the German release, or the first day at the
     * cinema when that is earlier or the only one known.
     */
    public function startsOn(): ?string
    {
        return $this->cinemaFilms->pluck('starts_on')->push($this->release_date)->filter()->min();
    }

    /**
     * @return HasMany<CinemaFilm, $this>
     */
    public function cinemaFilms(): HasMany
    {
        return $this->hasMany(CinemaFilm::class);
    }

    /**
     * @return HasMany<MovieWatch, $this>
     */
    public function watches(): HasMany
    {
        return $this->hasMany(MovieWatch::class);
    }
}
