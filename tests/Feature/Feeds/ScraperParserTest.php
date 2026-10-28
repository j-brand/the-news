<?php

use App\Services\Feeds\Parsing\FeedParseException;
use App\Services\Feeds\Parsing\ParsedFeed;
use App\Services\Feeds\Parsing\ScraperParser;

function scrape(array $config): ParsedFeed
{
    return (new ScraperParser)->parse(fixtureBody('html/scraper/news.html'), 'https://stadtwerke.example.org/aktuelles', $config);
}

test('items are built from selectors', function (array $config) {
    $feed = scrape($config);

    expect($feed->title)->toBe('Stadtwerke – Aktuelles')
        ->and($feed->items)->toHaveCount(2);

    [$first, $second] = $feed->items;
    expect($first->title)->toBe('Neue Wasserpreise ab 2027')
        ->and($first->url)->toBe('https://stadtwerke.example.org/aktuelles/wasserpreise-2027')
        ->and($first->guid)->toBe($first->url)
        ->and($first->contentHtml)->toContain('<strong>moderat</strong>')
        ->and($first->publishedAt?->toIso8601String())->toBe('2026-10-27T09:30:00+01:00')
        ->and($first->thumbnailUrl)->toBe('https://stadtwerke.example.org/bilder/wasser.jpg')
        ->and($second->title)->toBe('Baustelle Hauptstraße')
        ->and($second->url)->toBe('https://stadtwerke.example.org/aktuelles/baustelle')
        ->and($second->publishedAt?->format('Y-m-d'))->toBe('2026-10-26');
})->with([
    'css' => [['item' => 'article.teaser', 'title' => 'h2', 'content' => '.summary', 'date' => 'time, .datum']],
    'xpath' => [['selector_type' => 'xpath', 'item' => '//article[@class="teaser"]', 'title' => './/h2', 'content' => './/div[@class="summary"]', 'date' => './/time|.//span[@class="datum"]']],
]);

test('an explicit link selector wins over the title link', function () {
    $items = scrape(['item' => 'article.teaser', 'title' => 'h2', 'link' => 'a.mehr'])->items;

    expect($items[1]->url)->toBe('https://stadtwerke.example.org/aktuelles/baustelle');
});

test('invalid selectors fail with a parse error', function (array $config) {
    scrape($config);
})->with([
    'missing item selector' => [['title' => 'h2']],
    'broken css' => [['item' => 'article[']],
    'broken xpath' => [['selector_type' => 'xpath', 'item' => '//article[']],
])->throws(FeedParseException::class);
