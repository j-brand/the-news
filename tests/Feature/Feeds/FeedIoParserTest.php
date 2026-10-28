<?php

use App\Services\Feeds\Parsing\FeedIoParser;
use App\Services\Feeds\Parsing\FeedParseException;

beforeEach(fn () => $this->parser = new FeedIoParser);

test('it parses rss 2 with content:encoded, thumbnails and enclosures', function () {
    $feed = $this->parser->parse(fixtureBody('feeds/rss2.xml'), 'https://blog.example.com/feed');

    expect($feed->title)->toBe('Beispiel-Blog')
        ->and($feed->siteUrl)->toBe('https://blog.example.com/')
        ->and($feed->items)->toHaveCount(2);

    [$second, $first] = $feed->items;

    expect($second->guid)->toBe('post-2')
        ->and($second->url)->toBe('https://blog.example.com/2026/10/zweiter-artikel')
        ->and($second->author)->toBe('Erika Mustermann')
        ->and($second->contentHtml)->toContain('<strong>volle</strong>')
        ->and($second->summaryHtml)->toBe('Kurzfassung des zweiten Artikels.')
        ->and($second->thumbnailUrl)->toBe('https://blog.example.com/thumbs/2.jpg')
        ->and($second->categories)->toBe(['Bauen'])
        ->and($second->publishedAt?->toIso8601String())->toBe('2026-10-21T06:30:00+00:00')
        ->and($first->media)->toBe([[
            'url' => 'https://blog.example.com/podcast/1.mp3',
            'type' => 'audio/mpeg',
            'length' => 123456,
            'title' => null,
        ]]);
});

test('it uses the atom published date instead of updated', function () {
    $item = $this->parser->parse(fixtureBody('feeds/atom.xml'), 'https://atom.example.org/feed.atom')->items[0];

    expect($item->title)->toBe('Atom & mehr')
        ->and($item->publishedAt?->toIso8601String())->toBe('2026-10-21T18:00:00+00:00')
        ->and($item->updatedAt?->toIso8601String())->toBe('2026-10-21T18:30:02+00:00')
        ->and($item->contentHtml)->toBe('<p>Inhalt im <em>Atom</em>-Feed.</p>');
});

test('it parses json feed including the image', function () {
    $feed = $this->parser->parse(fixtureBody('feeds/feed.json'), 'https://json.example.net/feed.json');

    expect($feed->title)->toBe('JSON Beispiel')
        ->and($feed->items[0]->thumbnailUrl)->toBe('https://json.example.net/images/1.png')
        ->and($feed->items[0]->author)->toBe('Jason');
});

test('it extracts youtube video id, thumbnail and description', function () {
    $item = $this->parser->parse(fixtureBody('feeds/youtube.xml'), 'https://www.youtube.com/feeds/videos.xml')->items[0];

    expect($item->media[0]['video_id'] ?? null)->toBe('dQw4w9WgXcQ')
        ->and($item->thumbnailUrl)->toBe('https://i2.ytimg.com/vi/dQw4w9WgXcQ/hqdefault.jpg')
        ->and($item->contentHtml)->toContain('Beschreibung des Videos.')
        ->and($item->publishedAt?->toIso8601String())->toBe('2026-10-20T15:00:06+00:00');
});

test('it handles declared encodings and a leading BOM', function () {
    expect($this->parser->parse(fixtureBody('feeds/latin1.xml'), 'https://latin.example.com/')->items[0]->title)->toBe('Grüße aus Köln')
        ->and($this->parser->parse(fixtureBody('feeds/bom.xml'), 'https://bom.example.com/')->items[0]->title)->toBe('Mit BOM');
});

test('it rejects html documents', function () {
    expect($this->parser->looksLikeFeed(fixtureBody('feeds/broken.xml')))->toBeFalse();

    $this->parser->parse(fixtureBody('feeds/broken.xml'), 'https://example.com/');
})->throws(FeedParseException::class);

test('non-http site and logo links are dropped', function () {
    $body = '<?xml version="1.0"?><rss version="2.0"><channel><title>T</title>'
        .'<link>javascript:alert(document.cookie)</link><image><url>data:image/png;base64,AAAA</url></image>'
        .'<item><title>A</title><link>https://example.org/a</link></item></channel></rss>';

    $feed = $this->parser->parse($body, 'https://example.org/feed.xml');

    expect($feed->siteUrl)->toBeNull()
        ->and($feed->iconUrl)->toBeNull();
});
