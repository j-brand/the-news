<?php

namespace App\Services\Feeds\Resolvers;

use App\Services\Feeds\FeedRefresher;
use App\Services\Feeds\Parsing\FeedParseException;
use App\Services\Feeds\Parsing\FeedParser;
use App\Services\Feeds\Parsing\ParsedFeed;
use App\Services\Http\HttpFetchException;
use App\Services\Http\SafeHttpClient;

/**
 * Fetches a candidate feed URL and parses it, so resolvers only offer feeds that work.
 */
class FeedProbe
{
    public function __construct(
        private readonly SafeHttpClient $http,
        private readonly FeedParser $parser,
    ) {}

    public function check(string $url): ?ParsedFeed
    {
        try {
            $result = $this->http->get($url, ['Accept' => FeedRefresher::ACCEPT], 2 * 1024 * 1024);

            return $result->successful() ? $this->parser->parse($result->body, $result->url) : null;
        } catch (HttpFetchException|FeedParseException) {
            return null;
        }
    }
}
