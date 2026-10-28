<?php

namespace App\Services\Feeds\Resolvers;

use App\Enums\FeedType;
use App\Services\Feeds\Discovery\DiscoveredFeed;
use App\Services\Feeds\Discovery\FeedDiscoverer;
use App\Services\Http\HttpFetchException;
use App\Services\Http\SafeHttpClient;

/**
 * YouTube channels (/channel/UC…, /@handle, /c/…, /user/…, videos and shorts
 * of a channel) and playlists become `feeds/videos.xml` feeds.
 *
 * Channels get a second candidate without Shorts: the "UULF" uploads playlist
 * (unofficial), or, where that does not exist, the channel feed with a Shorts
 * filter applied on fetch (see ShortsFilter).
 */
class YouTubeResolver implements SourceResolver
{
    public const string FEED_BASE = 'https://www.youtube.com/feeds/videos.xml';

    private const array HOSTS = ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'youtu.be'];

    /** Skips the EU consent page when reading a channel page. */
    private const array PAGE_HEADERS = [
        'Cookie' => 'SOCS=CAI; CONSENT=YES+1',
        'Accept-Language' => 'de-DE,de;q=0.9,en;q=0.8',
    ];

    public function __construct(private readonly SafeHttpClient $http) {}

    public function supports(string $input): bool
    {
        $host = strtolower((string) parse_url(FeedDiscoverer::normalizeInput($input), PHP_URL_HOST));

        return in_array($host, self::HOSTS, true);
    }

    public function resolve(string $input): array
    {
        $url = self::canonical(FeedDiscoverer::normalizeInput($input));
        $path = (string) parse_url($url, PHP_URL_PATH);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        if (str_starts_with($path, '/feeds/videos.xml')) {
            return [new DiscoveredFeed($url, null, FeedType::YouTube)];
        }

        $playlist = is_string($query['list'] ?? null) ? $query['list'] : null;
        if ($playlist !== null && $path === '/playlist' && preg_match('/^[\w-]+$/', $playlist) === 1) {
            return [new DiscoveredFeed(self::FEED_BASE.'?playlist_id='.$playlist, null, FeedType::YouTube)];
        }

        [$channelId, $title] = preg_match('#^/channel/(UC[\w-]{22})#', $path, $m) === 1
            ? [$m[1], null]
            : $this->channelFromPage($url) ?? $this->channelFromApi($path) ?? [null, null];

        if ($channelId === null) {
            return [];
        }

        $channelFeed = self::FEED_BASE.'?channel_id='.$channelId;
        $withoutShorts = self::FEED_BASE.'?playlist_id=UULF'.substr($channelId, 2);

        return [
            new DiscoveredFeed($channelFeed, $title, FeedType::YouTube),
            $this->exists($withoutShorts)
                ? new DiscoveredFeed($withoutShorts, $this->withoutShortsTitle($title), FeedType::YouTube)
                : new DiscoveredFeed($channelFeed, $this->withoutShortsTitle($title), FeedType::YouTube, ['exclude_shorts' => true]),
        ];
    }

    /**
     * m.youtube.com, youtube.com → www.youtube.com; youtu.be/ID → watch?v=ID.
     */
    private static function canonical(string $url): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $path = (string) parse_url($url, PHP_URL_PATH);
        $query = parse_url($url, PHP_URL_QUERY);

        if ($host === 'youtu.be') {
            return 'https://www.youtube.com/watch?v='.rawurlencode(trim($path, '/'));
        }

        return 'https://www.youtube.com'.$path.($query !== null ? '?'.$query : '');
    }

    private function withoutShortsTitle(?string $title): string
    {
        return ($title ?? 'YouTube').' ('.__('without Shorts').')';
    }

    /**
     * Channel id and name from a channel, video or shorts page.
     *
     * @return array{0: string, 1: string|null}|null
     */
    private function channelFromPage(string $url): ?array
    {
        try {
            $result = $this->http->get($url, self::PAGE_HEADERS, 5 * 1024 * 1024);
        } catch (HttpFetchException) {
            return null;
        }

        $html = $result->body;
        $patterns = [
            '#<link rel="canonical" href="https://www\.youtube\.com/channel/(UC[\w-]{22})"#',
            '#"externalId":"(UC[\w-]{22})"#',
            '#<meta itemprop="(?:identifier|channelId)" content="(UC[\w-]{22})"#',
            '#"channelId":"(UC[\w-]{22})"#',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $html, $m) === 1) {
                $title = preg_match('#<meta property="og:title" content="([^"]+)"#', $html, $t) === 1
                    ? html_entity_decode($t[1], ENT_QUOTES | ENT_HTML5)
                    : null;

                // On a video page og:title is the video, not the channel.
                return [$m[1], str_contains($url, 'watch') || str_contains($url, '/shorts/') || str_contains($url, 'youtu.be') ? null : $title];
            }
        }

        return null;
    }

    /**
     * Fallback via the YouTube Data API (only when YOUTUBE_API_KEY is set).
     *
     * @return array{0: string, 1: string|null}|null
     */
    private function channelFromApi(string $path): ?array
    {
        $key = config('services.youtube.key');

        if (! is_string($key) || $key === '') {
            return null;
        }

        $parameter = match (true) {
            preg_match('#^/(@[\w.-]+)#', $path, $m) === 1 => 'forHandle='.rawurlencode($m[1]),
            preg_match('#^/user/([\w.-]+)#', $path, $m) === 1 => 'forUsername='.rawurlencode($m[1]),
            default => null,
        };

        if ($parameter === null) {
            return null;
        }

        try {
            $result = $this->http->get("https://www.googleapis.com/youtube/v3/channels?part=snippet&{$parameter}&key=".rawurlencode($key));
        } catch (HttpFetchException) {
            return null;
        }

        $item = json_decode($result->body, true)['items'][0] ?? null;

        return is_array($item) && is_string($item['id'] ?? null)
            ? [$item['id'], is_string($item['snippet']['title'] ?? null) ? $item['snippet']['title'] : null]
            : null;
    }

    private function exists(string $feedUrl): bool
    {
        try {
            return $this->http->status($feedUrl) === 200;
        } catch (HttpFetchException) {
            return false;
        }
    }
}
