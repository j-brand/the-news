<?php

namespace App\Models;

use Database\Factories\CinemaFilmFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A film on the cinema's website. The original version is listed as a film of
 * its own, so a movie can have several.
 *
 * @property int $id
 * @property int $external_id
 * @property int $movie_id
 * @property string $title
 * @property string|null $original_title
 * @property string $url
 * @property string|null $description
 * @property int|null $runtime_min
 * @property int|null $fsk
 * @property string|null $starts_on Y-m-d, as announced by the cinema
 * @property list<string> $directors
 * @property list<string> $cast
 * @property list<string> $trailers YouTube ids
 * @property string|null $poster_url
 * @property Carbon|null $details_fetched_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Movie $movie
 */
#[Fillable([
    'external_id', 'movie_id', 'title', 'original_title', 'url', 'description', 'runtime_min', 'fsk',
    'starts_on', 'directors', 'cast', 'trailers', 'poster_url', 'details_fetched_at',
])]
class CinemaFilm extends Model
{
    /** @use HasFactory<CinemaFilmFactory> */
    use HasFactory;

    /** @var array<string, mixed> */
    protected $attributes = ['directors' => '[]', 'cast' => '[]', 'trailers' => '[]'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'directors' => 'array',
            'cast' => 'array',
            'trailers' => 'array',
            'details_fetched_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Movie, $this>
     */
    public function movie(): BelongsTo
    {
        return $this->belongsTo(Movie::class);
    }

    /**
     * @return HasMany<Screening, $this>
     */
    public function screenings(): HasMany
    {
        return $this->hasMany(Screening::class);
    }
}
