<?php

namespace App\Models;

use Database\Factories\ScreeningFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $cinema_film_id
 * @property Carbon $starts_at
 * @property Carbon|null $ends_at
 * @property string|null $format 2D, 3D, …
 * @property string|null $version OV, OmU, …; null: dubbed
 * @property string|null $ticket_url
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['cinema_film_id', 'starts_at', 'ends_at', 'format', 'version', 'ticket_url'])]
class Screening extends Model
{
    /** @use HasFactory<ScreeningFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<CinemaFilm, $this>
     */
    public function cinemaFilm(): BelongsTo
    {
        return $this->belongsTo(CinemaFilm::class);
    }
}
