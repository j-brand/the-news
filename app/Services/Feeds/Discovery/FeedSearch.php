<?php

namespace App\Services\Feeds\Discovery;

use App\Services\Http\HttpFetchException;
use App\Services\Http\SafeHttpClient;
use App\Support\Url;
use Illuminate\Support\Str;

/**
 * Keyword search for feeds in Feedly's public directory
 * (`/v3/search/feeds`, see config thenews.feed_search). The endpoint is
 * undocumented and may change; results are only candidates, the feed itself
 * is fetched on subscribe as usual.
 */
class FeedSearch
{
    private const int MAX_BYTES = 1024 * 1024;

    private const int TIMEOUT = 10;

    public function __construct(private readonly SafeHttpClient $http) {}

    /**
     * Whether the input is a search term rather than an address or handle
     * ("heise", "linux news", but not "heise.de"). Anything that could be
     * an address stays on this server: no word may contain a slash, question
     * mark, colon or @, and the first word no dot ("node.js blog" counts as
     * an address, "intern.example/feed?token=… notes" is never sent away).
     */
    public static function isSearchTerm(string $input): bool
    {
        $words = preg_split('/\s+/u', trim($input), flags: PREG_SPLIT_NO_EMPTY) ?: [];

        if ($words === [] || str_contains($words[0], '.')) {
            return false;
        }

        foreach ($words as $word) {
            if (preg_match('#[/?:@]#', $word) === 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<DiscoveredFeed> best match first
     *
     * @throws FeedSearchException
     */
    public function search(string $query): array
    {
        $url = config('thenews.feed_search.url').'?'.http_build_query([
            'query' => trim($query),
            'count' => (int) config('thenews.feed_search.limit'),
            'locale' => (string) config('thenews.feed_search.locale'),
        ]);

        try {
            $result = $this->http->get($url, ['Accept' => 'application/json'], self::MAX_BYTES, self::TIMEOUT);
        } catch (HttpFetchException $e) {
            throw FeedSearchException::unavailable($e->getMessage(), $e);
        }

        $data = json_decode($result->body, true);

        if (! $result->successful() || ! is_array($data) || ! is_array($data['results'] ?? null)) {
            throw FeedSearchException::unavailable("HTTP {$result->status} or unexpected body");
        }

        $feeds = [];
        foreach ($data['results'] as $item) {
            $feed = is_array($item) ? $this->toFeed($item) : null;

            if ($feed !== null && ! isset($feeds[$feed->url])) {
                $feeds[$feed->url] = $feed;
            }
        }

        return array_values($feeds);
    }

    /**
     * @param  array<mixed>  $item
     */
    private function toFeed(array $item): ?DiscoveredFeed
    {
        $id = $item['feedId'] ?? $item['id'] ?? null;

        if (! is_string($id) || ! str_starts_with($id, 'feed/') || ! Url::isHttp(substr($id, 5))) {
            return null;
        }

        return new DiscoveredFeed(
            url: substr($id, 5),
            title: self::text($item['title'] ?? null, 250),
            description: self::text($item['description'] ?? null, 300),
            website: self::httpUrl($item['website'] ?? null),
            subscribers: is_int($item['subscribers'] ?? null) ? $item['subscribers'] : null,
            iconUrl: self::httpUrl($item['iconUrl'] ?? $item['visualUrl'] ?? null),
        );
    }

    private static function text(mixed $value, int $limit): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $text = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8')));

        return $text === '' ? null : Str::limit($text, $limit);
    }

    private static function httpUrl(mixed $value): ?string
    {
        return is_string($value) && Url::isHttp($value) ? $value : null;
    }
}
