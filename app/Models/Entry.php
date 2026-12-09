<?php

namespace App\Models;

use App\Support\Url;
use Database\Factories\EntryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * An article of a feed. Global; per-user state lives in UserEntry.
 *
 * @property int $id
 * @property int $feed_id
 * @property string $guid
 * @property string $guid_hash
 * @property string|null $url
 * @property string|null $url_hash
 * @property string|null $title
 * @property string|null $title_norm_hash
 * @property string|null $author
 * @property string|null $content_html
 * @property string|null $content_plain
 * @property string|null $summary
 * @property string|null $thumbnail_url
 * @property list<array<string, mixed>> $media
 * @property string|null $full_html
 * @property string|null $full_plain
 * @property string $full_status
 * @property Carbon|null $full_fetched_at
 * @property Carbon $published_at
 * @property Carbon|null $last_seen_at
 * @property Carbon|null $source_updated_at
 * @property string $content_hash
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Feed $feed
 */
#[Fillable([
    'feed_id', 'guid', 'guid_hash', 'url', 'url_hash', 'title', 'title_norm_hash', 'author',
    'content_html', 'content_plain', 'summary', 'thumbnail_url', 'media',
    'published_at', 'source_updated_at', 'content_hash', 'last_seen_at',
])]
class Entry extends Model
{
    /** @use HasFactory<EntryFactory> */
    use HasFactory;

    /** Enclosures without a type count as audio by their file extension. */
    private const string AUDIO_EXTENSIONS = '/\.(mp3|m4a|aac|oga|ogg|opus|flac|wav)$/i';

    protected $attributes = [
        'media' => '[]',
        'full_status' => 'none',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'media' => 'array',
            'published_at' => 'datetime',
            'source_updated_at' => 'datetime',
            'full_fetched_at' => 'datetime',
            'last_seen_at' => 'datetime',
        ];
    }

    /**
     * The first audio enclosure (podcast episode), for the reader's player. Plain http is
     * upgraded: the page is https, and the CSP allows media only from https hosts.
     *
     * @return array{url: string, type: string|null, length: int|null}|null
     */
    public function audio(): ?array
    {
        foreach ($this->media as $medium) {
            $url = $medium['url'] ?? null;
            $type = is_string($medium['type'] ?? null) ? strtolower($medium['type']) : null;

            if (! is_string($url) || ! Url::isHttp($url)) {
                continue;
            }

            $isAudio = $type !== null
                ? str_starts_with($type, 'audio/')
                : preg_match(self::AUDIO_EXTENSIONS, (string) parse_url($url, PHP_URL_PATH)) === 1;

            if ($isAudio) {
                return [
                    'url' => (string) preg_replace('#^http://#i', 'https://', $url),
                    'type' => $type,
                    'length' => is_int($medium['length'] ?? null) && $medium['length'] > 0 ? $medium['length'] : null,
                ];
            }
        }

        return null;
    }

    /**
     * @return BelongsTo<Feed, $this>
     */
    public function feed(): BelongsTo
    {
        return $this->belongsTo(Feed::class);
    }

    /**
     * @return HasMany<UserEntry, $this>
     */
    public function userEntries(): HasMany
    {
        return $this->hasMany(UserEntry::class);
    }
}
