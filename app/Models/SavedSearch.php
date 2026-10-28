<?php

namespace App\Models;

use App\Services\Search\SavedSearchMatcher;
use Database\Factories\SavedSearchFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * A full-text search shown as a virtual feed in the reader.
 *
 * @property int $id
 * @property int $user_id
 * @property string $name
 * @property string $query
 * @property int $position
 * @property int|null $feed_id
 * @property int|null $folder_id
 * @property int|null $max_age_days
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['user_id', 'name', 'query', 'position', 'feed_id', 'folder_id', 'max_age_days'])]
class SavedSearch extends Model
{
    /** @use HasFactory<SavedSearchFactory> */
    use HasFactory;

    protected $attributes = [
        'position' => 0,
    ];

    protected static function booted(): void
    {
        static::saved(function (SavedSearch $search): void {
            if ($search->wasRecentlyCreated || $search->wasChanged(['query', 'feed_id', 'folder_id', 'max_age_days'])) {
                app(SavedSearchMatcher::class)->rebuild($search);
            }
        });
    }

    /**
     * Precomputed matches.
     *
     * @return BelongsToMany<Entry, $this>
     */
    public function entries(): BelongsToMany
    {
        return $this->belongsToMany(Entry::class, 'saved_search_entries');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
