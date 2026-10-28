<?php

namespace App\Services\Feeds\Resolvers;

use App\Enums\FeedType;
use App\Services\Feeds\Discovery\DiscoveredFeed;
use App\Services\Feeds\Discovery\FeedDiscoverer;
use App\Services\Http\HttpFetchException;
use App\Services\Http\SafeHttpClient;

/**
 * Bluesky profiles (`https://bsky.app/profile/…`, `@name.bsky.social`, a DID).
 * The handle is resolved to its DID, so the feed survives handle changes.
 * Posts have no titles; the ingestor derives them from the text. Bluesky
 * offers no feeds for hashtags.
 */
class BlueskyResolver implements SourceResolver
{
    private const string RESOLVE_HANDLE = 'https://public.api.bsky.app/xrpc/com.atproto.identity.resolveHandle?handle=';

    public function __construct(
        private readonly SafeHttpClient $http,
        private readonly FeedProbe $probe,
    ) {}

    public function supports(string $input): bool
    {
        return $this->actor(trim($input)) !== null;
    }

    public function resolve(string $input): array
    {
        $actor = $this->actor(trim($input));
        $did = $actor !== null && str_starts_with($actor, 'did:') ? $actor : $this->didOf((string) $actor);

        if ($did === null) {
            return [];
        }

        $feedUrl = "https://bsky.app/profile/{$did}/rss";
        $parsed = $this->probe->check($feedUrl);

        return $parsed !== null ? [new DiscoveredFeed($feedUrl, $parsed->title, FeedType::Bluesky)] : [];
    }

    /**
     * Handle or DID from the input, or null when it is no Bluesky input.
     */
    private function actor(string $input): ?string
    {
        if (preg_match('/^did:(plc|web):[\w.:%-]+$/', $input) === 1) {
            return $input;
        }

        if (preg_match('/^@?([a-z0-9-]+\.bsky\.social)$/i', $input, $m) === 1) {
            return strtolower($m[1]);
        }

        $url = FeedDiscoverer::normalizeInput($input);

        if (strtolower((string) parse_url($url, PHP_URL_HOST)) === 'bsky.app'
            && preg_match('#^/profile/([^/]+)#', (string) parse_url($url, PHP_URL_PATH), $m) === 1) {
            return rawurldecode($m[1]);
        }

        return null;
    }

    private function didOf(string $handle): ?string
    {
        try {
            $result = $this->http->get(self::RESOLVE_HANDLE.rawurlencode($handle), ['Accept' => 'application/json']);
        } catch (HttpFetchException) {
            return null;
        }

        $did = json_decode($result->body, true)['did'] ?? null;

        return is_string($did) && str_starts_with($did, 'did:') ? $did : null;
    }
}
