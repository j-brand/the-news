<?php

namespace App\Services\Cinema;

use App\Services\Http\HttpFetchException;
use App\Services\Http\SafeHttpClient;

/**
 * Fetches a page or JSON of a cinema source; anything but a success is a CinemaException.
 */
class SourceClient
{
    private const int MAX_BYTES = 5 * 1024 * 1024;

    public function __construct(private readonly SafeHttpClient $http) {}

    /**
     * @throws CinemaException
     */
    public function body(string $url, string $accept = 'text/html', ?int $timeout = null): string
    {
        // Without the query: Wikidata's would fill the log.
        $name = strtok($url, '?');

        try {
            $result = $this->http->get($url, ['Accept' => $accept], self::MAX_BYTES, $timeout);
        } catch (HttpFetchException $e) {
            throw new CinemaException("{$name} could not be fetched", previous: $e);
        }

        if (! $result->successful()) {
            throw new CinemaException("{$name} answered with HTTP {$result->status}", $result->status);
        }

        return $result->body;
    }

    /**
     * @return array<mixed>
     *
     * @throws CinemaException
     */
    public function json(string $url, string $accept = 'application/json', ?int $timeout = null): array
    {
        $data = json_decode($this->body($url, $accept, $timeout), true);

        return is_array($data) ? $data : throw new CinemaException(strtok($url, '?').' sent no JSON');
    }
}
