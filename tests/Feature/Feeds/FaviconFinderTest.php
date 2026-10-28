<?php

use App\Jobs\FetchFeedIconJob;
use App\Models\Feed;
use App\Models\Subscription;
use App\Services\Feeds\FaviconFinder;
use App\Services\Feeds\FeedRefresher;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

function iconFeed(): Feed
{
    return Feed::factory()->create(['url' => 'https://site.example/feed.xml', 'site_url' => 'https://site.example/']);
}

test('the largest declared icon that is an image wins', function () {
    Http::fake([
        'https://site.example/' => Http::response(
            '<html><head><link rel="icon" href="/small.png" sizes="16x16"><link rel="apple-touch-icon" href="/touch.png"></head></html>',
            200,
            ['Content-Type' => 'text/html'],
        ),
        'https://site.example/touch.png' => Http::response('PNG', 200, ['Content-Type' => 'image/png']),
    ]);

    expect(app(FaviconFinder::class)->find(iconFeed()))->toBe('https://site.example/touch.png');
});

test('without declared icons favicon.ico is used, but only if it is an image', function (string $contentType, ?string $expected) {
    Http::fake([
        'https://site.example/' => Http::response('<html><head></head></html>', 200, ['Content-Type' => 'text/html']),
        'https://site.example/favicon.ico' => Http::response('ICO', 200, ['Content-Type' => $contentType]),
    ]);

    expect(app(FaviconFinder::class)->find(iconFeed()))->toBe($expected);
})->with([
    'image' => ['image/x-icon', 'https://site.example/favicon.ico'],
    'octet-stream ico' => ['application/octet-stream', 'https://site.example/favicon.ico'],
    'html error page' => ['text/html', null],
]);

test('the lookup runs after a successful fetch, at most once a month', function (?string $checkedAt, bool $queued) {
    Queue::fake();
    Http::fake(['https://site.example/feed.xml' => Http::response(fixtureBody('feeds/rss2.xml'))]);
    $feed = iconFeed();
    Subscription::factory()->for($feed)->create();
    $feed->forceFill(['icon_url' => null, 'icon_checked_at' => $checkedAt])->save();

    app(FeedRefresher::class)->refresh($feed);

    $queued
        ? Queue::assertPushed(FetchFeedIconJob::class)
        : Queue::assertNotPushed(FetchFeedIconJob::class);
})->with([
    'never checked' => [null, true],
    'checked yesterday' => [now()->subDay()->toIso8601String(), false],
    'checked long ago' => [now()->subDays(40)->toIso8601String(), true],
]);
