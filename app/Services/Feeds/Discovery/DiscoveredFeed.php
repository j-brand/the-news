<?php

namespace App\Services\Feeds\Discovery;

use App\Enums\FeedType;

final readonly class DiscoveredFeed
{
    /**
     * Description, website, subscribers and icon only come from the feed
     * search; they help choose a candidate and are not stored.
     *
     * @param  array<string, mixed>  $sourceConfig  stored on the feed (e.g. scraper selectors, shorts filter)
     */
    public function __construct(
        public string $url,
        public ?string $title = null,
        public FeedType $type = FeedType::Rss,
        public array $sourceConfig = [],
        public ?string $description = null,
        public ?string $website = null,
        public ?int $subscribers = null,
        public ?string $iconUrl = null,
    ) {}

    /**
     * Stable key for one candidate in forms (URL plus config).
     */
    public function key(): string
    {
        return hash('xxh3', $this->url.'|'.json_encode($this->sourceConfig));
    }

    /**
     * @return array{url: string, title: string|null, type: string, source_config: array<string, mixed>}
     */
    public function toArray(): array
    {
        return ['url' => $this->url, 'title' => $this->title, 'type' => $this->type->value, 'source_config' => $this->sourceConfig];
    }

    /**
     * @param  array{url: string, title?: string|null, type?: string, source_config?: array<string, mixed>}  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            $data['url'],
            $data['title'] ?? null,
            FeedType::tryFrom($data['type'] ?? '') ?? FeedType::Rss,
            $data['source_config'] ?? [],
        );
    }
}
