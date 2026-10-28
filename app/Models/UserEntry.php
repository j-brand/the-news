<?php

namespace App\Models;

use Database\Factories\UserEntryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Per-user state of an entry (read, starred, read later, hidden).
 *
 * @property int $id
 * @property int $user_id
 * @property int $entry_id
 * @property int $feed_id
 * @property Carbon $published_at
 * @property bool $is_read
 * @property bool $is_starred
 * @property bool $is_read_later
 * @property bool $is_hidden
 * @property string|null $hidden_reason
 * @property int|null $duplicate_of_entry_id
 * @property Carbon|null $read_changed_at
 * @property Carbon|null $starred_changed_at
 * @property Carbon|null $read_later_changed_at
 * @property int $content_rev
 * @property Carbon $created_at
 * @property-read Entry $entry
 */
#[Fillable([
    'user_id', 'entry_id', 'feed_id', 'published_at',
    'is_read', 'is_starred', 'is_read_later', 'is_hidden', 'hidden_reason', 'duplicate_of_entry_id',
    'read_changed_at', 'starred_changed_at', 'read_later_changed_at',
])]
class UserEntry extends Model
{
    /** @use HasFactory<UserEntryFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'published_at' => 'datetime',
            'is_read' => 'boolean',
            'is_starred' => 'boolean',
            'is_read_later' => 'boolean',
            'is_hidden' => 'boolean',
            'read_changed_at' => 'datetime',
            'starred_changed_at' => 'datetime',
            'read_later_changed_at' => 'datetime',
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
     * @return BelongsTo<Entry, $this>
     */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(Entry::class);
    }

    /**
     * @return BelongsTo<Feed, $this>
     */
    public function feed(): BelongsTo
    {
        return $this->belongsTo(Feed::class);
    }
}
