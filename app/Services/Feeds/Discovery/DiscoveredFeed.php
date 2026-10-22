<?php

namespace App\Services\Feeds\Discovery;

final readonly class DiscoveredFeed
{
    public function __construct(
        public string $url,
        public ?string $title = null,
        public string $type = 'rss',
    ) {}
}
