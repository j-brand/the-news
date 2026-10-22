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
    ) {}
}
