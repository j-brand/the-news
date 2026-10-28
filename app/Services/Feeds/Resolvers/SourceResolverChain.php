<?php

namespace App\Services\Feeds\Resolvers;

use App\Services\Feeds\Discovery\DiscoveredFeed;
use App\Services\Feeds\Discovery\FeedDiscoverer;
use App\Services\Http\HttpFetchException;

/**
 * Asks the special resolvers in order (YouTube, Mastodon, Bluesky) and falls
 * back to generic feed discovery (link tags, common paths).
 */
class SourceResolverChain
{
    /**
     * @param  list<SourceResolver>  $resolvers
     */
    public function __construct(
        private readonly array $resolvers,
        private readonly FeedDiscoverer $generic,
    ) {}

    /**
     * @return list<DiscoveredFeed>
     *
     * @throws HttpFetchException
     */
    public function resolve(string $input): array
    {
        $input = trim($input);

        foreach ($this->resolvers as $resolver) {
            if (! $resolver->supports($input)) {
                continue;
            }

            try {
                $found = $resolver->resolve($input);
            } catch (HttpFetchException) {
                $found = [];
            }

            if ($found !== []) {
                return $found;
            }
        }

        return $this->generic->discover($input);
    }
}
