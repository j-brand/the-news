<?php

namespace App\Models;

use App\Enums\FeedDelivery;
use App\Enums\FeedHealth;
use App\Enums\FeedType;
use App\Support\Url;
use Carbon\CarbonInterface;
use Database\Factories\FeedFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A source that is fetched once for all subscribers.
 *
 * @property int $id
 * @property FeedType $type
 * @property string $url
 * @property string $url_hash
 * @property string|null $site_url
 * @property string|null $title
 * @property string|null $description
 * @property string|null $icon_url
 * @property array<string, mixed> $source_config
 * @property string|null $etag
 * @property string|null $last_modified
 * @property Carbon|null $last_fetched_at
 * @property Carbon|null $last_success_at
 * @property Carbon|null $next_check_at
 * @property int $check_interval_min
 * @property int|null $min_interval_min
 * @property int $consecutive_failures
 * @property FeedHealth $health
 * @property string|null $last_error
 * @property int|null $last_http_status
 * @property string $entries_per_day
 * @property Carbon|null $disabled_at
 * @property Carbon|null $icon_checked_at
 * @property string|null $websub_hub
 * @property string|null $websub_topic
 * @property string|null $websub_secret
 * @property string|null $websub_state
 * @property Carbon|null $websub_expires_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['type', 'url', 'site_url', 'title', 'description', 'icon_url', 'source_config'])]
class Feed extends Model
{
    /** @use HasFactory<FeedFactory> */
    use HasFactory;

    protected $attributes = [
        'type' => 'rss',
        'source_config' => '{}',
        'health' => 'ok',
        'check_interval_min' => 60,
        'consecutive_failures' => 0,
    ];

    protected static function booted(): void
    {
        static::saving(function (Feed $feed): void {
            if (! $feed->exists || $feed->isDirty(['url', 'source_config'])) {
                $feed->url_hash = self::hashFor($feed->url, $feed->source_config);
            }
        });
    }

    /**
     * Identity of a feed: normalised URL, plus the selector config for scraper
     * feeds (two different scrapers of the same page are different feeds).
     *
     * @param  array<string, mixed>  $sourceConfig
     */
    public static function hashFor(string $url, array $sourceConfig = []): string
    {
        $key = Url::normalize($url);

        if ($sourceConfig !== []) {
            ksort($sourceConfig);
            $key .= '|'.json_encode($sourceConfig);
        }

        return hash('sha256', $key);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => FeedType::class,
            'health' => FeedHealth::class,
            'source_config' => 'array',
            'last_fetched_at' => 'datetime',
            'last_success_at' => 'datetime',
            'next_check_at' => 'datetime',
            'disabled_at' => 'datetime',
            'icon_checked_at' => 'datetime',
            'websub_secret' => 'encrypted',
            'websub_expires_at' => 'datetime',
            'entries_per_day' => 'decimal:2',
        ];
    }

    /**
     * @return HasMany<Subscription, $this>
     */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    /**
     * @return HasMany<Entry, $this>
     */
    public function entries(): HasMany
    {
        return $this->hasMany(Entry::class);
    }

    /**
     * @return HasMany<FeedFetchLog, $this>
     */
    public function fetchLogs(): HasMany
    {
        return $this->hasMany(FeedFetchLog::class);
    }

    /**
     * Feeds that should be fetched now: enabled, due, and with at least one subscriber.
     *
     * @param  Builder<Feed>  $query
     */
    public function scopeDue(Builder $query): void
    {
        $query->whereNull('disabled_at')
            ->where('type', '!=', FeedType::Saved)
            ->where(fn (Builder $q) => $q->whereNull('next_check_at')->orWhere('next_check_at', '<=', now()))
            ->whereHas('subscriptions');
    }

    /**
     * The user's "saved links" collection (links saved for later, imported
     * items without a feed), created and subscribed on first use.
     */
    public static function savedLinksOf(User $user): self
    {
        $url = "the-news:saved:{$user->id}";
        $feed = self::query()->firstOrCreate(
            ['url_hash' => self::hashFor($url)],
            ['url' => $url, 'type' => FeedType::Saved, 'title' => __('Saved links')],
        );
        Subscription::query()->firstOrCreate(['user_id' => $user->id, 'feed_id' => $feed->id]);

        return $feed;
    }

    /**
     * Publish time of the newest entry; preloaded with
     * `withMax('entries', 'published_at')` when many feeds are listed.
     */
    public function newestEntryAt(): ?Carbon
    {
        $newest = array_key_exists('entries_max_published_at', $this->attributes)
            ? $this->attributes['entries_max_published_at']
            : $this->entries()->max('published_at');

        return $newest !== null ? Carbon::parse($newest) : null;
    }

    public function delivery(): FeedDelivery
    {
        // Filled by the user, never fetched.
        if ($this->type === FeedType::Saved) {
            return FeedDelivery::Ok;
        }

        $failingSince = now()->subDays((int) config('thenews.fetch.failing_after_days'));

        if ($this->disabled_at !== null
            || ($this->consecutive_failures > 0 && ($this->last_success_at ?? $this->created_at)?->lessThan($failingSince))) {
            return FeedDelivery::Failing;
        }

        $silentSince = now()->subDays((int) config('thenews.fetch.silent_after_days'));
        // Old items are never stored, so a feed of only those has no entry at all.
        $silent = $this->newestEntryAt()?->lessThan($silentSince)
            ?? $this->created_at?->lessThan($failingSince)
            ?? false;

        return $silent ? FeedDelivery::Silent : FeedDelivery::Ok;
    }

    /**
     * When the feed last delivered, if it does not any more (null: never).
     */
    public function deliverySince(): ?CarbonInterface
    {
        return match ($this->delivery()) {
            FeedDelivery::Ok => null,
            FeedDelivery::Failing => $this->last_success_at,
            FeedDelivery::Silent => $this->newestEntryAt(),
        };
    }

    /** The hub pushes updates (verified and not expired). */
    public function hasActiveWebSub(): bool
    {
        return $this->websub_state === 'active' && $this->websub_expires_at?->isFuture() === true;
    }

    /**
     * Path token of the WebSub callback, so only the hub we subscribed at
     * (which got the URL) can call it for this feed.
     */
    public function websubToken(): string
    {
        return substr(hash_hmac('sha256', "websub|{$this->id}", (string) config('app.key')), 0, 32);
    }

    public function displayTitle(): string
    {
        return $this->title ?: (parse_url($this->url, PHP_URL_HOST) ?: $this->url);
    }
}
