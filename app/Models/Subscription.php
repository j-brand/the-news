<?php

namespace App\Models;

use Database\Factories\SubscriptionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A user's subscription to a (global) feed, with per-user overrides.
 *
 * @property int $id
 * @property int $user_id
 * @property int $feed_id
 * @property int|null $folder_id
 * @property string|null $title_override
 * @property int $position
 * @property bool $fetch_full_text
 * @property int|null $retention_days
 * @property int|null $expire_hours
 * @property string|null $view_mode
 * @property array<string, mixed> $options
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Feed $feed
 * @property-read Folder|null $folder
 */
#[Fillable(['user_id', 'feed_id', 'folder_id', 'title_override', 'position', 'fetch_full_text', 'retention_days', 'expire_hours', 'view_mode', 'options'])]
class Subscription extends Model
{
    /** @use HasFactory<SubscriptionFactory> */
    use HasFactory;

    protected $attributes = [
        'options' => '{}',
        'fetch_full_text' => false,
        'position' => 0,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'fetch_full_text' => 'boolean',
            'options' => 'array',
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
     * @return BelongsTo<Feed, $this>
     */
    public function feed(): BelongsTo
    {
        return $this->belongsTo(Feed::class);
    }

    /**
     * @return BelongsTo<Folder, $this>
     */
    public function folder(): BelongsTo
    {
        return $this->belongsTo(Folder::class);
    }

    public function displayTitle(): string
    {
        return $this->title_override ?: $this->feed->displayTitle();
    }
}
