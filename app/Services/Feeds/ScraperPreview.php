<?php

namespace App\Services\Feeds;

use App\Services\Feeds\Parsing\FeedParseException;
use App\Services\Feeds\Parsing\ParsedItem;
use App\Services\Feeds\Parsing\ScraperParser;
use App\Services\Http\HttpFetchException;
use App\Services\Http\SafeHttpClient;

/**
 * Live preview for the scraper form: what the selectors find on the page.
 */
class ScraperPreview
{
    public function __construct(
        private readonly SafeHttpClient $http,
        private readonly ScraperParser $parser,
    ) {}

    /**
     * @param  array<string, mixed>  $config
     * @return array{title: string|null, items: list<array{title: string|null, url: string|null, date: string|null, image: string|null}>, error: string|null}
     */
    public function run(string $url, array $config, int $limit = 10): array
    {
        try {
            $result = $this->http->get($url, ['Accept' => 'text/html,application/xhtml+xml']);

            if (! $result->successful()) {
                throw new HttpFetchException("HTTP {$result->status}");
            }

            $feed = $this->parser->parse($result->body, $result->url, $config);
        } catch (HttpFetchException|FeedParseException $e) {
            return ['title' => null, 'items' => [], 'error' => $e->getMessage()];
        }

        return [
            'title' => $feed->title,
            'items' => array_map(fn (ParsedItem $item) => [
                'title' => $item->title,
                'url' => $item->url,
                'date' => $item->publishedAt?->format('d.m.Y H:i'),
                'image' => $item->thumbnailUrl,
            ], array_slice($feed->items, 0, $limit)),
            'error' => null,
        ];
    }
}
