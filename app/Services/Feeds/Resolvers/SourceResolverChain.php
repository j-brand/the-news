<?php

namespace App\Services\Feeds\Resolvers;

use App\Services\Feeds\Discovery\DiscoveredFeed;
use App\Services\Feeds\Discovery\FeedDiscoverer;
use App\Services\Feeds\Discovery\FeedSearch;
use App\Services\Feeds\Discovery\FeedSearchException;
use App\Services\Http\HttpFetchException;

/**
 * Search terms go to the feed search; addresses and handles are asked of the
 * special resolvers in order (YouTube, Mastodon, Bluesky), falling back to
 * generic feed discovery (link tags, common paths).
 */
class SourceResolverChain
{
    /**
     * @param  list<SourceResolver>  $resolvers
     */
    public function __construct(
        private readonly array $resolvers,
        private readonly FeedDiscoverer $generic,
        private readonly FeedSearch $search,
    ) {}

    /**
     * @param  bool  $allowSearch  whether search terms may be sent to the feed search (user setting)
     * @return list<DiscoveredFeed>
     *
     * @throws HttpFetchException
     * @throws FeedSearchException
     */
    public function resolve(string $input, bool $allowSearch = true): array
    {
        $input = trim($input);

        if (FeedSearch::isSearchTerm($input)) {
            return $allowSearch ? $this->search->search($input) : throw FeedSearchException::disabled();
        }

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
