<?php

namespace App\Support;

final class Url
{
    /**
     * Canonical form used for identity: lower-case scheme and host, no default
     * port, no fragment. Path and query stay untouched because they are
     * significant for many feeds.
     */
    public static function normalize(string $url): string
    {
        $url = trim($url);
        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['host'])) {
            return $url;
        }

        $scheme = strtolower($parts['scheme'] ?? 'http');
        $host = strtolower($parts['host']);
        $port = $parts['port'] ?? null;

        if (($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443)) {
            $port = null;
        }

        $auth = isset($parts['user'])
            ? $parts['user'].(isset($parts['pass']) ? ':'.$parts['pass'] : '').'@'
            : '';

        return $scheme.'://'.$auth.$host
            .($port !== null ? ':'.$port : '')
            .($parts['path'] ?? '/')
            .(isset($parts['query']) ? '?'.$parts['query'] : '');
    }

    /**
     * Resolve a possibly relative reference against a base URL (RFC 3986, section 5.2).
     */
    public static function resolve(string $reference, string $base): string
    {
        $reference = trim($reference);

        if ($reference === '') {
            return $base;
        }

        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $reference) === 1) {
            return $reference;
        }

        $baseParts = parse_url($base);

        if ($baseParts === false || ! isset($baseParts['scheme'], $baseParts['host'])) {
            return $reference;
        }

        $scheme = $baseParts['scheme'];

        if (str_starts_with($reference, '//')) {
            return $scheme.':'.$reference;
        }

        $authority = $baseParts['host'].(isset($baseParts['port']) ? ':'.$baseParts['port'] : '');
        $origin = $scheme.'://'.$authority;
        $basePath = $baseParts['path'] ?? '/';

        if (str_starts_with($reference, '#')) {
            return $origin.$basePath.(isset($baseParts['query']) ? '?'.$baseParts['query'] : '').$reference;
        }

        if (str_starts_with($reference, '?')) {
            return $origin.$basePath.$reference;
        }

        $path = str_starts_with($reference, '/')
            ? $reference
            : substr($basePath, 0, (int) strrpos($basePath, '/') + 1).$reference;

        $suffix = '';
        if (($cut = strcspn($path, '?#')) < strlen($path)) {
            $suffix = substr($path, $cut);
            $path = substr($path, 0, $cut);
        }

        return $origin.self::removeDotSegments($path).$suffix;
    }

    public static function isHttp(string $url): bool
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        return in_array($scheme, ['http', 'https'], true) && parse_url($url, PHP_URL_HOST) !== null;
    }

    private static function removeDotSegments(string $path): string
    {
        $output = [];

        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                if (count($output) > 1) {
                    array_pop($output);
                }
            } elseif ($segment !== '.') {
                $output[] = $segment;
            }
        }

        $result = implode('/', $output);

        if (str_ends_with($path, '/.') || str_ends_with($path, '/..')) {
            $result .= '/';
        }

        return str_starts_with($result, '/') ? $result : '/'.$result;
    }
}
