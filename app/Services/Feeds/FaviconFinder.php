<?php

namespace App\Services\Feeds;

use App\Models\Feed;
use App\Services\Http\HttpFetchException;
use App\Services\Http\SafeHttpClient;
use App\Support\Url;
use Dom\HTMLDocument;

/**
 * Finds an icon for a feed without one: the icons a site declares (largest
 * first, apple-touch-icon preferred), then /favicon.ico. A candidate counts
 * only when it actually is an image.
 */
class FaviconFinder
{
    private const int MAX_ICON_BYTES = 512 * 1024;

    public function __construct(private readonly SafeHttpClient $http) {}

    public function find(Feed $feed): ?string
    {
        $site = $feed->site_url ?? $feed->url;
        $origin = self::origin($site);

        if ($origin === null) {
            return null;
        }

        foreach ([...$this->declaredIcons($site), $origin.'/favicon.ico'] as $candidate) {
            if ($this->isImage($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function declaredIcons(string $pageUrl): array
    {
        try {
            $result = $this->http->get($pageUrl, ['Accept' => 'text/html'], 2 * 1024 * 1024);
        } catch (HttpFetchException) {
            return [];
        }

        if (! $result->successful() || ! str_contains($result->contentType(), 'html')) {
            return [];
        }

        $icons = [];
        $document = HTMLDocument::createFromString($result->body, LIBXML_NOERROR);

        foreach ($document->querySelectorAll('link[rel][href]') as $link) {
            $rel = strtolower((string) $link->getAttribute('rel'));

            if (! preg_match('/\b(icon|apple-touch-icon)\b/', $rel)) {
                continue;
            }

            $href = Url::resolve((string) $link->getAttribute('href'), $result->url);
            $size = (int) explode('x', strtolower((string) $link->getAttribute('sizes')))[0];
            // apple-touch-icons are big and square; SVG favicons scale.
            $score = str_contains($rel, 'apple-touch-icon') ? 1000 : ($size ?: (str_ends_with($href, '.svg') ? 500 : 16));

            if (Url::isHttp($href)) {
                $icons[$href] = max($icons[$href] ?? 0, $score);
            }
        }

        arsort($icons);

        return array_keys($icons);
    }

    private function isImage(string $url): bool
    {
        try {
            $result = $this->http->get($url, ['Accept' => 'image/*'], self::MAX_ICON_BYTES);
        } catch (HttpFetchException) {
            return false;
        }

        $type = $result->contentType();

        // Some servers send .ico files as octet-stream.
        return $result->successful() && $result->body !== ''
            && (str_starts_with($type, 'image/') || ($type === 'application/octet-stream' && str_ends_with(strtolower($url), '.ico')));
    }

    private static function origin(string $url): ?string
    {
        $scheme = parse_url($url, PHP_URL_SCHEME);
        $host = parse_url($url, PHP_URL_HOST);
        $port = parse_url($url, PHP_URL_PORT);

        return is_string($scheme) && is_string($host) ? $scheme.'://'.$host.($port !== null ? ':'.$port : '') : null;
    }
}
