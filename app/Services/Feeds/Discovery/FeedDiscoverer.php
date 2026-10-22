<?php

namespace App\Services\Feeds\Discovery;

use App\Services\Feeds\FeedRefresher;
use App\Services\Feeds\Parsing\FeedParseException;
use App\Services\Feeds\Parsing\FeedParser;
use App\Services\Http\HttpFetchException;
use App\Services\Http\SafeHttpClient;
use App\Support\Url;
use Dom\HTMLDocument;

/**
 * Finds feeds for whatever the user pasted: a feed URL, a website, or a bare domain.
 */
class FeedDiscoverer
{
    private const array FEED_TYPES = [
        'application/rss+xml',
        'application/atom+xml',
        'application/feed+json',
        'application/json',
        'application/rdf+xml',
        'text/xml',
        'application/xml',
    ];

    private const array COMMON_PATHS = [
        '/feed', '/rss', '/feed.xml', '/rss.xml', '/atom.xml', '/index.xml', '/feed.json', '/feed/atom', '/blog/feed',
    ];

    public function __construct(
        private readonly SafeHttpClient $http,
        private readonly FeedParser $parser,
    ) {}

    /**
     * @return list<DiscoveredFeed>
     *
     * @throws HttpFetchException when the given URL itself cannot be fetched
     */
    public function discover(string $input): array
    {
        $url = self::normalizeInput($input);
        $result = $this->http->get($url, ['Accept' => FeedRefresher::ACCEPT.', text/html;q=0.7']);

        if (! $result->successful()) {
            throw new HttpFetchException("HTTP {$result->status} for {$url}");
        }

        if ($this->parser->looksLikeFeed($result->body)) {
            return [new DiscoveredFeed($result->url, $this->titleOf($result->body, $result->url))];
        }

        $found = $this->fromLinkTags($result->body, $result->url);

        return $found !== [] ? $found : $this->probeCommonPaths($result->url);
    }

    public static function normalizeInput(string $input): string
    {
        $input = trim($input);

        if (preg_match('#^feed:(//)?#i', $input) === 1) {
            $input = (string) preg_replace('#^feed:(//)?#i', '', $input);
        }

        $url = preg_match('#^https?://#i', $input) === 1 ? $input : 'https://'.$input;

        return parse_url($url, PHP_URL_PATH) === null ? Url::normalize($url) : $url;
    }

    /**
     * @return list<DiscoveredFeed>
     */
    private function fromLinkTags(string $html, string $pageUrl): array
    {
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $base = $document->querySelector('base[href]')?->getAttribute('href');
        $base = $base !== null ? Url::resolve($base, $pageUrl) : $pageUrl;

        $feeds = [];
        foreach ($document->querySelectorAll('link[rel~="alternate"][href]') as $link) {
            $type = strtolower(trim((string) $link->getAttribute('type')));

            if (! in_array($type, self::FEED_TYPES, true)) {
                continue;
            }

            $href = Url::resolve((string) $link->getAttribute('href'), $base);

            if (Url::isHttp($href) && ! isset($feeds[$href])) {
                $title = trim((string) $link->getAttribute('title'));
                $feeds[$href] = new DiscoveredFeed($href, $title !== '' ? $title : null);
            }
        }

        return array_values($feeds);
    }

    /**
     * @return list<DiscoveredFeed>
     */
    private function probeCommonPaths(string $pageUrl): array
    {
        $origin = parse_url($pageUrl, PHP_URL_SCHEME).'://'.parse_url($pageUrl, PHP_URL_HOST)
            .(parse_url($pageUrl, PHP_URL_PORT) ? ':'.parse_url($pageUrl, PHP_URL_PORT) : '');

        foreach (self::COMMON_PATHS as $path) {
            try {
                $result = $this->http->get($origin.$path, ['Accept' => FeedRefresher::ACCEPT], 2 * 1024 * 1024);
            } catch (HttpFetchException) {
                continue;
            }

            if ($result->successful() && $this->parser->looksLikeFeed($result->body)) {
                return [new DiscoveredFeed($result->url, $this->titleOf($result->body, $result->url))];
            }
        }

        return [];
    }

    private function titleOf(string $body, string $url): ?string
    {
        try {
            return $this->parser->parse($body, $url)->title;
        } catch (FeedParseException) {
            return null;
        }
    }
}
