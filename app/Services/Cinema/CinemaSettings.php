<?php

namespace App\Services\Cinema;

use App\Support\Url;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * The configured cinema (config thenews.cinema) and when each source last answered.
 */
class CinemaSettings
{
    public const string PROGRAM = 'program';

    public const string RELEASES = 'releases';

    private const int REMEMBER_DAYS = 90;

    public function enabled(): bool
    {
        return $this->url() !== '';
    }

    /**
     * Address of the cinema's website without a trailing slash; empty when the feature is off.
     */
    public function url(): string
    {
        $url = rtrim((string) config('thenews.cinema.url'), '/');

        return Url::isHttp($url) ? $url : '';
    }

    public function name(): string
    {
        $name = trim((string) config('thenews.cinema.name'));

        return $name !== '' ? $name : (string) parse_url($this->url(), PHP_URL_HOST);
    }

    /**
     * Whether posters and descriptions come from TMDB, too (needs a key).
     */
    public function usesTmdb(): bool
    {
        return $this->enabled() && $this->tmdbKey() !== '';
    }

    public function tmdbKey(): string
    {
        return trim((string) config('thenews.cinema.tmdb_key'));
    }

    public function now(): CarbonImmutable
    {
        return CarbonImmutable::now((string) config('thenews.cinema.timezone'));
    }

    /**
     * First day of the releases shown (Y-m-d).
     */
    public function firstDay(): string
    {
        return $this->now()->subDays((int) config('thenews.cinema.past_days'))->toDateString();
    }

    /**
     * Last day of the releases shown (Y-m-d).
     */
    public function lastDay(): string
    {
        return $this->now()->addDays((int) config('thenews.cinema.future_days'))->toDateString();
    }

    /**
     * @param  self::PROGRAM|self::RELEASES  $source
     */
    public function markUpdated(string $source): void
    {
        Cache::put("cinema:updated:{$source}", now()->toIso8601ZuluString(), now()->addDays(self::REMEMBER_DAYS));
    }

    /**
     * @param  self::PROGRAM|self::RELEASES  $source
     */
    public function updatedAt(string $source): ?CarbonImmutable
    {
        $time = Cache::get("cinema:updated:{$source}");

        return is_string($time) ? CarbonImmutable::parse($time) : null;
    }

    /**
     * Sources without a successful fetch for too long.
     *
     * @return list<self::PROGRAM|self::RELEASES>
     */
    public function staleSources(): array
    {
        if (! $this->enabled()) {
            return [];
        }

        $limit = now()->subHours((int) config('thenews.cinema.stale_after_hours'));

        return array_values(array_filter(
            [self::PROGRAM, self::RELEASES],
            fn (string $source): bool => $this->updatedAt($source)?->lessThan($limit) ?? true,
        ));
    }
}
