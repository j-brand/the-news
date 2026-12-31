<?php

namespace App\Models;

use Database\Factories\MovieWatchFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A film on a user's list. Taken off, the row stays: its `changed_at` decides
 * against older changes from other devices.
 *
 * @property int $id
 * @property int $user_id
 * @property int $movie_id
 * @property bool $is_watched
 * @property Carbon $changed_at
 * @property Carbon|null $showtimes_notified_at
 * @property Carbon|null $release_notified_at
 * @property-read Movie $movie
 */
#[Fillable(['user_id', 'movie_id', 'is_watched', 'changed_at', 'showtimes_notified_at', 'release_notified_at'])]
class MovieWatch extends Model
{
    /** @use HasFactory<MovieWatchFactory> */
    use HasFactory;

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_watched' => 'boolean',
            'changed_at' => 'datetime',
            'showtimes_notified_at' => 'datetime',
            'release_notified_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Movie, $this>
     */
    public function movie(): BelongsTo
    {
        return $this->belongsTo(Movie::class);
    }
}
