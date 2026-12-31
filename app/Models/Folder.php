<?php

namespace App\Models;

use App\Enums\UnreadIndicator;
use Database\Factories\FolderFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property string $name
 * @property int $position
 * @property int|null $expire_hours
 * @property UnreadIndicator $unread_indicator
 * @property bool $ai_enabled
 * @property bool $digest_enabled
 * @property bool $in_my_feed Rated articles show in "My feed" (only with ai_enabled).
 * @property-read int|null $subscriptions_count
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['user_id', 'name', 'position', 'expire_hours', 'unread_indicator', 'ai_enabled', 'digest_enabled', 'in_my_feed'])]
class Folder extends Model
{
    /** @use HasFactory<FolderFactory> */
    use HasFactory;

    protected $attributes = [
        'unread_indicator' => 'count',
        'ai_enabled' => false,
        'digest_enabled' => false,
        'in_my_feed' => true,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'unread_indicator' => UnreadIndicator::class,
            'ai_enabled' => 'boolean',
            'digest_enabled' => 'boolean',
            'in_my_feed' => 'boolean',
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
     * @return HasMany<Subscription, $this>
     */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }
}
