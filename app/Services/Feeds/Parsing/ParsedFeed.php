<?php

namespace App\Services\Feeds\Parsing;

final readonly class ParsedFeed
{
    /**
     * @param  list<ParsedItem>  $items
     */
    public function __construct(
        public ?string $title,
        public ?string $siteUrl,
        public ?string $description = null,
        public ?string $iconUrl = null,
        public array $items = [],
        /** WebSub hub announced by the feed, and the topic URL to subscribe to. */
        public ?string $hubUrl = null,
        public ?string $selfUrl = null,
    ) {}
}
