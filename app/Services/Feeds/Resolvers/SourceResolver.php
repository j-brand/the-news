<?php

namespace App\Services\Feeds\Resolvers;

use App\Services\Feeds\Discovery\DiscoveredFeed;
use App\Services\Http\HttpFetchException;

/**
 * Turns what a user pasted for a special source (YouTube channel, Mastodon
 * account, …) into feed candidates.
 */
interface SourceResolver
{
    /**
     * Cheap check on the input alone, without network access.
     */
    public function supports(string $input): bool;

    /**
     * Feed candidates, best first; empty when the input is not resolvable
     * here after all (the chain then falls back to generic discovery).
     *
     * @return list<DiscoveredFeed>
     *
     * @throws HttpFetchException
     */
    public function resolve(string $input): array;
}
