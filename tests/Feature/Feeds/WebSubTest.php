<?php

use App\Jobs\FetchFeedJob;
use App\Jobs\WebSubSubscribeJob;
use App\Models\Feed;
use App\Models\Subscription;
use App\Services\Feeds\FeedRefresher;
use App\Services\Feeds\Parsing\FeedParser;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

const HUB = 'https://hub.example.net/';

function atomWithHub(): string
{
    return str_replace(
        '<link href="https://atom.example.org/feed.atom" rel="self" />',
        '<link href="https://atom.example.org/feed.atom" rel="self" /><link href="'.HUB.'" rel="hub" />',
        fixtureBody('feeds/atom.xml'),
    );
}

function websubFeed(array $attributes = []): Feed
{
    $feed = Feed::factory()->create([
        'url' => 'https://atom.example.org/feed.atom',
        'websub_hub' => HUB,
        'websub_topic' => 'https://atom.example.org/feed.atom',
        'websub_secret' => 'geheim',
        'websub_state' => 'pending',
        ...$attributes,
    ]);
    Subscription::factory()->create(['feed_id' => $feed->id]);

    return $feed;
}

/**
 * @param  array<string, string>  $params
 */
function callbackUrl(Feed $feed, array $params = [], ?string $token = null): string
{
    return route('websub.callback', ['feed' => $feed->id, 'token' => $token ?? $feed->websubToken()])
        .($params === [] ? '' : '?'.http_build_query($params));
}

beforeEach(function () {
    config(['thenews.websub.enabled' => true]);
});

test('the parser reads hub and self links from Atom and RSS', function () {
    $rss = str_replace(
        '<channel>',
        '<channel><atom:link xmlns:atom="http://www.w3.org/2005/Atom" rel="hub" href="https://pubsubhubbub.example.com/" /><atom:link xmlns:atom="http://www.w3.org/2005/Atom" rel="self" href="https://blog.example.com/feed.xml" />',
        fixtureBody('feeds/rss2.xml'),
    );

    $atom = app(FeedParser::class)->parse(atomWithHub(), 'https://atom.example.org/feed.atom');
    $fromRss = app(FeedParser::class)->parse($rss, 'https://blog.example.com/feed.xml');

    expect([$atom->hubUrl, $atom->selfUrl])->toBe([HUB, 'https://atom.example.org/feed.atom'])
        ->and([$fromRss->hubUrl, $fromRss->selfUrl])->toBe(['https://pubsubhubbub.example.com/', 'https://blog.example.com/feed.xml']);
});

test('a fetch that finds a hub queues a subscription', function () {
    Queue::fake();
    Http::fake(['https://atom.example.org/feed.atom' => Http::response(atomWithHub())]);
    $feed = Feed::factory()->create(['url' => 'https://atom.example.org/feed.atom']);
    Subscription::factory()->create(['feed_id' => $feed->id]);

    app(FeedRefresher::class)->refresh($feed);

    expect($feed->refresh()->only('websub_hub', 'websub_topic'))
        ->toBe(['websub_hub' => HUB, 'websub_topic' => 'https://atom.example.org/feed.atom']);
    Queue::assertPushed(WebSubSubscribeJob::class, fn (WebSubSubscribeJob $job) => $job->feedId === $feed->id && $job->mode === 'subscribe');
});

test('nothing is subscribed while WebSub is disabled', function () {
    config(['thenews.websub.enabled' => false]);
    Queue::fake();
    Http::fake(['https://atom.example.org/feed.atom' => Http::response(atomWithHub())]);
    $feed = Feed::factory()->create(['url' => 'https://atom.example.org/feed.atom']);
    Subscription::factory()->create(['feed_id' => $feed->id]);

    app(FeedRefresher::class)->refresh($feed);

    Queue::assertNotPushed(WebSubSubscribeJob::class);
});

test('an active subscription only polls as a rare fallback', function () {
    Queue::fake();
    Http::fake(['https://atom.example.org/feed.atom' => Http::response(atomWithHub())]);
    $feed = websubFeed(['websub_state' => 'active', 'websub_expires_at' => now()->addDays(5), 'check_interval_min' => 30]);

    app(FeedRefresher::class)->refresh($feed);

    expect($feed->refresh()->check_interval_min)->toBe(360);
    Queue::assertNotPushed(WebSubSubscribeJob::class);
});

test('the subscribe job sends the request to the hub', function () {
    Http::fake([HUB => Http::response('', 202)]);
    $feed = websubFeed(['websub_secret' => null, 'websub_state' => null]);

    WebSubSubscribeJob::dispatchSync($feed->id);

    $feed->refresh();
    expect($feed->websub_state)->toBe('pending')
        ->and($feed->websub_secret)->toHaveLength(40);
    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request->url() === HUB
        && $request->body() === http_build_query([
            'hub.mode' => 'subscribe',
            'hub.topic' => 'https://atom.example.org/feed.atom',
            'hub.callback' => callbackUrl($feed),
            'hub.secret' => $feed->websub_secret,
            'hub.lease_seconds' => '864000',
        ]));
});

test('a hub that rejects the request marks the feed as denied', function () {
    Http::fake([HUB => Http::response('nope', 400)]);
    $feed = websubFeed(['websub_state' => null]);

    WebSubSubscribeJob::dispatchSync($feed->id);

    expect($feed->refresh()->websub_state)->toBe('denied');
});

test('the hub verification is confirmed with the challenge', function () {
    $feed = websubFeed();

    $this->get(callbackUrl($feed, [
        'hub.mode' => 'subscribe',
        'hub.topic' => 'https://atom.example.org/feed.atom',
        'hub.challenge' => 'abc123',
        'hub.lease_seconds' => '86400',
    ]))->assertOk()->assertSeeText('abc123');

    $feed->refresh();
    expect($feed->websub_state)->toBe('active')
        ->and($feed->hasActiveWebSub())->toBeTrue()
        ->and((int) round(now()->diffInHours($feed->websub_expires_at)))->toBe(24);
});

test('verifications with a wrong topic, token or unexpected mode are refused', function (array $params, ?string $token, ?string $state) {
    $feed = websubFeed(['websub_state' => $state]);

    $this->get(callbackUrl($feed, $params, $token))->assertNotFound();

    expect($feed->refresh()->websub_state)->toBe($state);
})->with([
    'wrong topic' => [['hub.mode' => 'subscribe', 'hub.topic' => 'https://evil.example/', 'hub.challenge' => 'x'], null, 'pending'],
    'wrong token' => [['hub.mode' => 'subscribe', 'hub.topic' => 'https://atom.example.org/feed.atom', 'hub.challenge' => 'x'], str_repeat('a', 32), 'pending'],
    'unsubscribe we did not ask for' => [['hub.mode' => 'unsubscribe', 'hub.topic' => 'https://atom.example.org/feed.atom', 'hub.challenge' => 'x'], null, 'active'],
]);

test('a notification with a valid signature schedules a fetch', function (string $algorithm) {
    Queue::fake();
    $feed = websubFeed(['websub_state' => 'active', 'next_check_at' => now()->addHours(5)]);
    $body = atomWithHub();

    $this->call('POST', callbackUrl($feed), server: [
        'HTTP_X_HUB_SIGNATURE' => $algorithm.'='.hash_hmac($algorithm, $body, 'geheim'),
        'CONTENT_TYPE' => 'application/atom+xml',
    ], content: $body)->assertStatus(202);

    expect($feed->refresh()->next_check_at->lessThanOrEqualTo(now()))->toBeTrue();
    Queue::assertPushed(FetchFeedJob::class);
})->with(['sha1', 'sha256']);

test('a notification with a wrong or missing signature is refused', function (?string $signature) {
    Queue::fake();
    $feed = websubFeed(['websub_state' => 'active']);

    $this->call('POST', callbackUrl($feed), server: array_filter(['HTTP_X_HUB_SIGNATURE' => $signature]), content: 'body')
        ->assertForbidden();

    Queue::assertNotPushed(FetchFeedJob::class);
})->with([
    'wrong secret' => ['sha256='.hash_hmac('sha256', 'body', 'falsch')],
    'missing' => [null],
]);

test('renewal extends expiring subscriptions and ends those nobody follows', function () {
    Queue::fake();
    $expiring = websubFeed(['websub_state' => 'active', 'websub_expires_at' => now()->addDay()]);
    $fresh = websubFeed(['url' => 'https://fresh.example.org/feed', 'websub_state' => 'active', 'websub_expires_at' => now()->addDays(9)]);
    $orphan = Feed::factory()->create(['websub_hub' => HUB, 'websub_topic' => 'https://x.example/', 'websub_state' => 'active', 'websub_expires_at' => now()->addDays(9)]);

    $this->artisan('websub:renew')->assertSuccessful();

    Queue::assertPushed(WebSubSubscribeJob::class, 2);
    Queue::assertPushed(WebSubSubscribeJob::class, fn ($job) => $job->feedId === $expiring->id && $job->mode === 'subscribe');
    Queue::assertPushed(WebSubSubscribeJob::class, fn ($job) => $job->feedId === $orphan->id && $job->mode === 'unsubscribe');
    Queue::assertNotPushed(WebSubSubscribeJob::class, fn ($job) => $job->feedId === $fresh->id);
});

test('unsubscribing is confirmed to the hub after the job asked for it', function () {
    Http::fake([HUB => Http::response('', 202)]);
    $feed = Feed::factory()->create(['websub_hub' => HUB, 'websub_topic' => 'https://x.example/', 'websub_state' => 'active']);

    WebSubSubscribeJob::dispatchSync($feed->id, 'unsubscribe');

    expect($feed->refresh()->websub_state)->toBeNull();
    $this->get(callbackUrl($feed, ['hub.mode' => 'unsubscribe', 'hub.topic' => 'https://x.example/', 'hub.challenge' => 'bye']))
        ->assertOk()->assertSeeText('bye');
});
