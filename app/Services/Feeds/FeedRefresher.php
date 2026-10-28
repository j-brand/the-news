<?php

namespace App\Services\Feeds;

use App\Enums\FeedHealth;
use App\Enums\FeedType;
use App\Enums\FetchOutcome;
use App\Jobs\FetchFeedIconJob;
use App\Models\Feed;
use App\Models\FeedFetchLog;
use App\Services\Feeds\Parsing\FeedParseException;
use App\Services\Feeds\Parsing\FeedParser;
use App\Services\Feeds\Parsing\ParsedFeed;
use App\Services\Feeds\Parsing\ScraperParser;
use App\Services\Feeds\Scheduling\IntervalCalculator;
use App\Services\Http\HttpFetchException;
use App\Services\Http\HttpResult;
use App\Services\Http\SafeHttpClient;
use App\Services\Ingest\EntryIngestor;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Fetches one feed: conditional GET, parse, ingest, then updates scheduling,
 * health and the fetch log.
 */
class FeedRefresher
{
    public const string ACCEPT = 'application/rss+xml, application/atom+xml, application/feed+json, application/json;q=0.9, application/xml;q=0.9, text/xml;q=0.8, */*;q=0.5';

    public function __construct(
        private readonly SafeHttpClient $http,
        private readonly FeedParser $parser,
        private readonly EntryIngestor $ingestor,
        private readonly IntervalCalculator $intervals,
        private readonly ScraperParser $scraper,
        private readonly ShortsFilter $shorts,
    ) {}

    public function refresh(Feed $feed): FetchOutcome
    {
        $startedAt = CarbonImmutable::now();
        $timer = hrtime(true);
        $result = null;

        try {
            $result = $this->http->get($feed->url, $this->conditionalHeaders($feed));

            if ($result->status === 304) {
                return $this->finish($feed, $startedAt, $timer, FetchOutcome::NotModified, $result);
            }

            if ($result->status === 410) {
                $this->markDead($feed, 'HTTP 410 Gone');

                return $this->finish($feed, $startedAt, $timer, FetchOutcome::Error, $result, error: 'HTTP 410 Gone');
            }

            if (! $result->successful()) {
                return $this->fail($feed, $startedAt, $timer, "HTTP {$result->status}", $result);
            }

            $parsed = $this->parse($feed, $result);
        } catch (HttpFetchException|FeedParseException $e) {
            return $this->fail($feed, $startedAt, $timer, $e->getMessage(), $result);
        }

        $ingested = $this->ingestor->ingest($feed, $parsed);

        $this->applyMetadata($feed, $parsed, $result);
        $feed->forceFill([
            'consecutive_failures' => 0,
            'health' => FeedHealth::Ok,
            'last_error' => null,
            'last_success_at' => $startedAt,
            'entries_per_day' => $this->entriesPerDay($feed),
            'check_interval_min' => $this->intervals->afterSuccess(
                $feed->check_interval_min,
                $ingested->newCount(),
                $this->recentPublishDates($feed),
                $feed->min_interval_min,
            ),
        ]);

        $outcome = $this->finish($feed, $startedAt, $timer, FetchOutcome::Ok, $result, newEntries: $ingested->newCount());
        $this->queueIconLookup($feed);

        return $outcome;
    }

    /**
     * Feeds without an icon get a favicon lookup, at most once a month.
     */
    private function queueIconLookup(Feed $feed): void
    {
        if ($feed->icon_url === null
            && ($feed->icon_checked_at === null || $feed->icon_checked_at->lessThan(now()->subDays(30)))) {
            FetchFeedIconJob::dispatch($feed->id);
        }
    }

    /**
     * @return array<string, string>
     */
    private function conditionalHeaders(Feed $feed): array
    {
        return array_filter([
            'Accept' => self::ACCEPT,
            'If-None-Match' => $feed->etag,
            'If-Modified-Since' => $feed->last_modified,
        ]);
    }

    /**
     * @throws FeedParseException
     */
    private function parse(Feed $feed, HttpResult $result): ParsedFeed
    {
        if ($feed->type === FeedType::Scraper) {
            return $this->scraper->parse($result->body, $result->url, $feed->source_config);
        }

        $parsed = $this->parser->parse($result->body, $result->url);

        if ($feed->type === FeedType::YouTube && ($feed->source_config['exclude_shorts'] ?? false) === true) {
            return new ParsedFeed(
                title: $parsed->title,
                siteUrl: $parsed->siteUrl,
                description: $parsed->description,
                iconUrl: $parsed->iconUrl,
                items: $this->shorts->withoutShorts($feed, $parsed->items),
            );
        }

        return $parsed;
    }

    private function applyMetadata(Feed $feed, ParsedFeed $parsed, HttpResult $result): void
    {
        $feed->forceFill([
            'title' => $parsed->title !== null ? Str::limit($parsed->title, 250, '') : $feed->title,
            'site_url' => $parsed->siteUrl ?? $feed->site_url,
            'description' => $parsed->description ?? $feed->description,
            'icon_url' => $parsed->iconUrl ?? $feed->icon_url,
            'etag' => $result->header('etag'),
            'last_modified' => $result->header('last-modified'),
        ]);

        // Follow permanent redirects unless another feed already owns the new URL.
        if ($result->permanentUrl !== null && $result->permanentUrl !== $feed->url) {
            $hash = Feed::hashFor($result->permanentUrl, $feed->source_config);

            if (! Feed::query()->where('url_hash', $hash)->exists()) {
                $feed->url = $result->permanentUrl;
            }
        }
    }

    private function fail(Feed $feed, CarbonImmutable $startedAt, int $timer, string $error, ?HttpResult $result): FetchOutcome
    {
        $failures = $feed->consecutive_failures + 1;
        $lastSuccess = $feed->last_success_at ?? $feed->created_at;
        $deadAfterDays = (int) config('thenews.fetch.dead_after_days');

        $feed->forceFill([
            'consecutive_failures' => $failures,
            'health' => $failures >= 3 ? FeedHealth::Error : FeedHealth::Warning,
            'last_error' => Str::limit($error, 1000),
        ]);

        if ($failures >= (int) config('thenews.fetch.dead_after_failures')
            && ($lastSuccess === null || $lastSuccess->lessThan($startedAt->subDays($deadAfterDays)))) {
            $this->markDead($feed, $error);
        }

        return $this->finish($feed, $startedAt, $timer, FetchOutcome::Error, $result, error: $error);
    }

    private function markDead(Feed $feed, string $error): void
    {
        $feed->forceFill([
            'health' => FeedHealth::Dead,
            'last_error' => Str::limit($error, 1000),
            'disabled_at' => CarbonImmutable::now(),
        ]);
    }

    private function finish(
        Feed $feed,
        CarbonImmutable $startedAt,
        int $timer,
        FetchOutcome $outcome,
        ?HttpResult $result,
        int $newEntries = 0,
        ?string $error = null,
    ): FetchOutcome {
        $interval = match ($outcome) {
            FetchOutcome::Error => $this->intervals->afterFailure($feed->check_interval_min, $feed->consecutive_failures),
            FetchOutcome::NotModified => $this->intervals->afterSuccess($feed->check_interval_min, 0, [], $feed->min_interval_min),
            FetchOutcome::Ok => $feed->check_interval_min,
        };

        if ($outcome === FetchOutcome::NotModified) {
            $feed->forceFill([
                'check_interval_min' => $interval,
                'consecutive_failures' => 0,
                'health' => FeedHealth::Ok,
                'last_error' => null,
                'last_success_at' => $startedAt,
            ]);
        }

        $retryAfter = $this->retryAfterMinutes($result);

        $feed->forceFill([
            'last_fetched_at' => $startedAt,
            'last_http_status' => $result?->status,
            'next_check_at' => $startedAt->addMinutes(max($interval, $retryAfter ?? 0)),
        ])->save();

        FeedFetchLog::create([
            'feed_id' => $feed->id,
            'started_at' => $startedAt,
            'duration_ms' => (int) ((hrtime(true) - $timer) / 1_000_000),
            'http_status' => $result?->status,
            'result' => $outcome,
            'new_entries' => $newEntries,
            'bytes' => $result !== null ? strlen($result->body) : null,
            'error' => $error !== null ? Str::limit($error, 1000) : null,
        ]);

        return $outcome;
    }

    private function retryAfterMinutes(?HttpResult $result): ?int
    {
        $header = $result?->header('retry-after');

        if ($header === null || $header === '') {
            return null;
        }

        $seconds = is_numeric($header)
            ? (int) $header
            : (int) CarbonImmutable::now()->diffInSeconds(CarbonImmutable::parse($header), absolute: false);

        return $seconds > 0 ? (int) ceil($seconds / 60) : null;
    }

    /**
     * @return list<CarbonImmutable>
     */
    private function recentPublishDates(Feed $feed): array
    {
        return array_values($feed->entries()
            ->latest('published_at')
            ->limit(20)
            ->pluck('published_at')
            ->map(fn ($date) => CarbonImmutable::parse($date))
            ->all());
    }

    private function entriesPerDay(Feed $feed): float
    {
        $count = $feed->entries()->where('published_at', '>=', now()->subDays(7))->count();

        return round($count / 7, 2);
    }
}
