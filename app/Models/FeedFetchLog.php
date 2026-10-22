<?php

namespace App\Models;

use App\Enums\FetchOutcome;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $feed_id
 * @property Carbon $started_at
 * @property int $duration_ms
 * @property int|null $http_status
 * @property FetchOutcome $result
 * @property int $new_entries
 * @property int|null $bytes
 * @property string|null $error
 */
#[Fillable(['feed_id', 'started_at', 'duration_ms', 'http_status', 'result', 'new_entries', 'bytes', 'error'])]
class FeedFetchLog extends Model
{
    public $timestamps = false;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'result' => FetchOutcome::class,
        ];
    }

    /**
     * @return BelongsTo<Feed, $this>
     */
    public function feed(): BelongsTo
    {
        return $this->belongsTo(Feed::class);
    }
}
