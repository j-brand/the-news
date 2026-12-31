<?php

namespace App\Models;

use App\Enums\FeedDelivery;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use NotificationChannels\WebPush\HasPushSubscriptions;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property bool $is_admin
 * @property string $timezone
 * @property string|null $telegram_chat_id
 * @property array<string, mixed> $settings
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable implements FilamentUser, MustVerifyEmail, PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasPushSubscriptions, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
            'is_admin' => 'boolean',
            'settings' => 'array',
        ];
    }

    /**
     * Every verified user manages their own subscriptions in the admin panel;
     * global areas (e.g. health of all feeds) are additionally gated by `is_admin`.
     */
    public function canAccessPanel(Panel $panel): bool
    {
        return $this->hasVerifiedEmail();
    }

    /**
     * @return HasMany<Folder, $this>
     */
    public function folders(): HasMany
    {
        return $this->hasMany(Folder::class);
    }

    /**
     * @return HasMany<Subscription, $this>
     */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    /**
     * @return HasMany<UserEntry, $this>
     */
    public function userEntries(): HasMany
    {
        return $this->hasMany(UserEntry::class);
    }

    public function routeNotificationForTelegram(): ?string
    {
        return $this->telegram_chat_id;
    }

    /**
     * Whether notifications on this channel can reach the user at all.
     */
    public function canReceive(string $channel): bool
    {
        return match ($channel) {
            'webpush' => $this->pushSubscriptions()->exists(),
            'telegram' => filled($this->telegram_chat_id) && filled(config('services.telegram-bot-api.token')),
            default => false,
        };
    }

    /**
     * Whether search terms in "Add feed" may go to the feed search (Feedly). On by default.
     */
    public function feedSearchEnabled(): bool
    {
        return (bool) ($this->settings['feed_search'] ?? true);
    }

    /**
     * Duplicate detection settings: defaults from config/rules.php, overridden by the user.
     *
     * @return array{enabled: bool, by_title: bool, window_hours: int, action: string}
     */
    public function duplicateSettings(): array
    {
        $defaults = (array) config('rules.duplicates');
        $own = is_array($this->settings['duplicates'] ?? null) ? $this->settings['duplicates'] : [];
        $merged = [...$defaults, ...$own];

        return [
            'enabled' => (bool) ($merged['enabled'] ?? true),
            'by_title' => (bool) ($merged['by_title'] ?? false),
            'window_hours' => max(1, (int) ($merged['window_hours'] ?? 48)),
            'action' => ($merged['action'] ?? 'hide') === 'mark_read' ? 'mark_read' : 'hide',
        ];
    }

    /**
     * Claude settings with defaults (config thenews.ai); unknown models fall back to the default.
     *
     * merge_stories: further articles reporting the same news are treated as duplicates;
     * preferred_feeds: feed ids, most preferred first, for which article stays;
     * my_feed_digest: a briefing of "my feed" at the digest times;
     * my_feed_digest_push: announced by push on the user's devices.
     *
     * @return array{interests: string, enrich_model: string, digest_model: string, budget_usd: float, digest_times: list<string>, merge_stories: bool, preferred_feeds: list<int>, my_feed_digest: bool, my_feed_digest_push: bool}
     */
    public function aiSettings(): array
    {
        $own = is_array($this->settings['ai'] ?? null) ? $this->settings['ai'] : [];
        $models = array_keys((array) config('thenews.ai.models'));
        $default = (string) config('thenews.ai.default_model');
        $model = fn (mixed $value): string => is_string($value) && in_array($value, $models, true) ? $value : $default;
        $times = array_values(array_filter(
            is_array($own['digest_times'] ?? null) ? $own['digest_times'] : (array) config('thenews.ai.default_digest_times'),
            fn (mixed $time): bool => is_string($time) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) === 1,
        ));
        sort($times);

        return [
            'interests' => trim((string) ($own['interests'] ?? '')),
            'enrich_model' => $model($own['enrich_model'] ?? null),
            'digest_model' => $model($own['digest_model'] ?? null),
            'budget_usd' => max(0.0, (float) ($own['budget_usd'] ?? config('thenews.ai.default_budget_usd'))),
            'digest_times' => $times,
            'merge_stories' => (bool) ($own['merge_stories'] ?? true),
            'preferred_feeds' => array_values(array_unique(array_map(
                intval(...),
                array_filter(is_array($own['preferred_feeds'] ?? null) ? $own['preferred_feeds'] : [], is_numeric(...)),
            ))),
            'my_feed_digest' => (bool) ($own['my_feed_digest'] ?? false),
            'my_feed_digest_push' => (bool) ($own['my_feed_digest_push'] ?? true),
        ];
    }

    /**
     * Push notifications of the cinema section, both on by default.
     *
     * watched_push: showtimes and releases of the films on the user's list;
     * weekly_push: what starts on Thursday.
     *
     * @return array{watched_push: bool, weekly_push: bool}
     */
    public function cinemaSettings(): array
    {
        $own = is_array($this->settings['cinema'] ?? null) ? $this->settings['cinema'] : [];

        return [
            'watched_push' => (bool) ($own['watched_push'] ?? true),
            'weekly_push' => (bool) ($own['weekly_push'] ?? true),
        ];
    }

    /**
     * Subscribed feeds that no longer bring articles, as the reader flags them.
     *
     * @return Collection<int, Feed>
     */
    public function feedsWithProblems(): Collection
    {
        return Feed::query()
            ->whereIn('id', $this->subscriptions()->select('feed_id'))
            ->withMax('entries', 'published_at')
            ->get()
            ->filter(fn (Feed $feed): bool => $feed->delivery() !== FeedDelivery::Ok)
            ->values();
    }

    /**
     * @return HasMany<Rule, $this>
     */
    public function rules(): HasMany
    {
        return $this->hasMany(Rule::class);
    }

    /**
     * @return HasMany<SavedSearch, $this>
     */
    public function savedSearches(): HasMany
    {
        return $this->hasMany(SavedSearch::class);
    }

    /**
     * @return HasMany<Tag, $this>
     */
    public function tags(): HasMany
    {
        return $this->hasMany(Tag::class);
    }
}
