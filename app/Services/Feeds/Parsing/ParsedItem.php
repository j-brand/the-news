<?php

namespace App\Services\Feeds\Parsing;

use Carbon\CarbonImmutable;

final readonly class ParsedItem
{
    /**
     * @param  list<array{url: string, type: string|null, length: int|null, title: string|null, video_id?: string}>  $media
     * @param  list<string>  $categories
     */
    public function __construct(
        public ?string $guid,
        public ?string $url,
        public ?string $title,
        public ?string $author = null,
        public ?string $contentHtml = null,
        public ?string $summaryHtml = null,
        public ?CarbonImmutable $publishedAt = null,
        public ?CarbonImmutable $updatedAt = null,
        public ?string $thumbnailUrl = null,
        public array $media = [],
        public array $categories = [],
    ) {}
}
