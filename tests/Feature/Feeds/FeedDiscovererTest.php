<?php

use App\Services\Feeds\Discovery\FeedDiscoverer;
use Illuminate\Support\Facades\Http;

test('a direct feed url is recognised', function () {
    Http::fake(['https://blog.example.com/feed.xml' => Http::response(fixtureBody('feeds/rss2.xml'))]);

    $found = app(FeedDiscoverer::class)->discover('blog.example.com/feed.xml');

    expect($found)->toHaveCount(1)
        ->and($found[0]->url)->toBe('https://blog.example.com/feed.xml')
        ->and($found[0]->title)->toBe('Beispiel-Blog');
});

test('feeds are found via link tags', function () {
    Http::fake(['https://blog.example.com/' => Http::response(fixtureBody('html/blog.html'), 200, ['Content-Type' => 'text/html'])]);

    $found = app(FeedDiscoverer::class)->discover('https://blog.example.com/');

    expect(array_map(fn ($f) => [$f->url, $f->title], $found))->toBe([
        ['https://blog.example.com/feed.xml', 'Alle Artikel'],
        ['https://blog.example.com/comments.atom', 'Kommentare'],
    ]);
});

test('common paths are probed when the page has no link tags', function () {
    Http::fake([
        'https://plain.example.com/' => Http::response('<html><body>nix</body></html>'),
        'https://plain.example.com/feed' => Http::response('', 404),
        'https://plain.example.com/rss' => Http::response(fixtureBody('feeds/atom.xml')),
        '*' => Http::response('', 404),
    ]);

    $found = app(FeedDiscoverer::class)->discover('plain.example.com');

    expect($found)->toHaveCount(1)
        ->and($found[0]->url)->toBe('https://plain.example.com/rss');
});
