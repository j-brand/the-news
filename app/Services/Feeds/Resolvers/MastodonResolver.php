<?php

namespace App\Services\Feeds\Resolvers;

use App\Enums\FeedType;
use App\Services\Feeds\Discovery\DiscoveredFeed;
use App\Services\Feeds\Discovery\FeedDiscoverer;
use App\Services\Http\HttpFetchException;
use App\Services\Http\SafeHttpClient;

/**
 * Mastodon accounts and hashtags: `@user@instance`, `https://instance/@user`,
 * remote profiles (`https://my.instance/@user@other.instance`) and
 * `https://instance/tags/name`. Accounts on other instances are looked up via
 * WebFinger. Boosts are not part of Mastodon's RSS feeds.
 */
class MastodonResolver implements SourceResolver
{
    private const string HANDLE = '/^@?([\w.]+)@([a-z0-9.-]+\.[a-z]{2,})$/i';

    public function __construct(
        private readonly SafeHttpClient $http,
        private readonly FeedProbe $probe,
    ) {}

    public function supports(string $input): bool
    {
        if (preg_match(self::HANDLE, trim($input)) === 1) {
            return true;
        }

        $path = (string) parse_url(FeedDiscoverer::normalizeInput($input), PHP_URL_PATH);

        return preg_match('#^/@[\w.]+(@[a-z0-9.-]+)?/?$#i', $path) === 1
            || preg_match('#^/tags/[\p{L}\p{N}_]+/?$#u', $path) === 1;
    }

    public function resolve(string $input): array
    {
        $feedUrl = $this->feedUrl(trim($input));
        $parsed = $this->probe->check($feedUrl);

        return $parsed !== null ? [new DiscoveredFeed($feedUrl, $parsed->title, FeedType::Mastodon)] : [];
    }

    private function feedUrl(string $input): string
    {
        if (preg_match(self::HANDLE, $input, $m) === 1) {
            return $this->profileOf($m[1], $m[2]).'.rss';
        }

        $url = FeedDiscoverer::normalizeInput($input);
        $host = (string) parse_url($url, PHP_URL_HOST);
        $path = rtrim((string) parse_url($url, PHP_URL_PATH), '/');

        if (preg_match('#^/@([\w.]+)@([a-z0-9.-]+)$#i', $path, $m) === 1) {
            return $this->profileOf($m[1], $m[2]).'.rss';
        }

        return "https://{$host}{$path}.rss";
    }

    /**
     * Profile URL of user@host via WebFinger; the conventional /@user when that fails.
     */
    private function profileOf(string $user, string $host): string
    {
        $fallback = "https://{$host}/@{$user}";

        try {
            $result = $this->http->get(
                "https://{$host}/.well-known/webfinger?resource=".rawurlencode("acct:{$user}@{$host}"),
                ['Accept' => 'application/jrd+json, application/json'],
            );
        } catch (HttpFetchException) {
            return $fallback;
        }

        foreach ((array) (json_decode($result->body, true)['links'] ?? []) as $link) {
            if (is_array($link) && ($link['rel'] ?? null) === 'http://webfinger.net/rel/profile-page' && is_string($link['href'] ?? null)) {
                return rtrim($link['href'], '/');
            }
        }

        return $fallback;
    }
}
