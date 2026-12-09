<?php

use App\Enums\FeedHealth;
use App\Enums\FeedType;
use App\Enums\FetchOutcome;
use App\Jobs\FetchFeedJob;
use App\Models\Entry;
use App\Models\Feed;
use App\Models\Subscription;
use App\Models\UserEntry;
use App\Services\Feeds\FeedRefresher;
use App\Services\Ingest\EntryIngestor;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

function refresh(Feed $feed): FetchOutcome
{
    return app(FeedRefresher::class)->refresh($feed);
}

beforeEach(function () {
    $this->feed = Feed::factory()->create(['url' => 'https://blog.example.com/feed.xml', 'title' => null]);
    $this->subscription = Subscription::factory()->create(['feed_id' => $this->feed->id]);
});

test('a first fetch stores entries and delivers them to subscribers', function () {
    Http::fake(['https://blog.example.com/feed.xml' => Http::response(fixtureBody('feeds/rss2.xml'), 200, ['ETag' => '"v1"'])]);

    expect(refresh($this->feed))->toBe(FetchOutcome::Ok);

    $this->feed->refresh();
    expect($this->feed->title)->toBe('Beispiel-Blog')
        ->and($this->feed->etag)->toBe('"v1"')
        ->and($this->feed->health)->toBe(FeedHealth::Ok)
        ->and($this->feed->next_check_at)->not->toBeNull()
        ->and(Entry::count())->toBe(2)
        ->and(UserEntry::where('user_id', $this->subscription->user_id)->where('is_read', false)->count())->toBe(2);

    $entry = Entry::where('guid', 'post-2')->firstOrFail();
    expect($entry->content_html)->toContain('href="https://blog.example.com/link"')
        ->and($entry->content_html)->not->toContain('<script')
        ->and($entry->summary)->toBe('Kurzfassung des zweiten Artikels.')
        ->and($entry->thumbnail_url)->toBe('https://blog.example.com/thumbs/2.jpg');

    expect($this->feed->fetchLogs()->first()?->result)->toBe(FetchOutcome::Ok);
});

test('it sends conditional headers and handles 304', function () {
    $this->feed->forceFill(['etag' => '"v1"', 'last_modified' => 'Wed, 21 Oct 2026 08:00:00 GMT'])->save();
    Http::fake(['*' => Http::response('', 304)]);

    expect(refresh($this->feed))->toBe(FetchOutcome::NotModified);

    Http::assertSent(fn (Request $r) => $r->header('If-None-Match') === ['"v1"']
        && $r->header('If-Modified-Since') === ['Wed, 21 Oct 2026 08:00:00 GMT']);
});

test('refetching does not duplicate entries and updates changed content without marking unread', function () {
    Http::fakeSequence('https://blog.example.com/feed.xml')
        ->push(fixtureBody('feeds/rss2.xml'))
        ->push(str_replace('Zweiter Artikel über Häuser', 'Zweiter Artikel (aktualisiert)', fixtureBody('feeds/rss2.xml')));

    refresh($this->feed);
    UserEntry::query()->update(['is_read' => true]);

    refresh($this->feed->refresh());

    $entry = Entry::where('guid', 'post-2')->firstOrFail();
    $state = UserEntry::where('entry_id', $entry->id)->firstOrFail();

    expect(Entry::count())->toBe(2)
        ->and($entry->title)->toBe('Zweiter Artikel (aktualisiert)')
        ->and($state->is_read)->toBeTrue()
        ->and($state->content_rev)->toBe(1);
});

test('failures back off and degrade health', function () {
    Http::fake(['*' => Http::response('oops', 500)]);

    refresh($this->feed);
    $this->feed->refresh();
    expect($this->feed->health)->toBe(FeedHealth::Warning)
        ->and($this->feed->consecutive_failures)->toBe(1)
        ->and($this->feed->last_error)->toBe('HTTP 500');

    refresh($this->feed);
    refresh($this->feed->refresh());
    expect($this->feed->refresh()->health)->toBe(FeedHealth::Error)
        ->and($this->feed->check_interval_min)->toBe(60);
});

test('a parse error counts as failure', function () {
    Http::fake(['*' => Http::response(fixtureBody('feeds/broken.xml'))]);

    expect(refresh($this->feed))->toBe(FetchOutcome::Error)
        ->and($this->feed->refresh()->last_error)->toContain('Not a readable feed');
});

test('410 gone disables the feed', function () {
    Http::fake(['*' => Http::response('', 410)]);

    refresh($this->feed);

    expect($this->feed->refresh()->health)->toBe(FeedHealth::Dead)
        ->and($this->feed->disabled_at)->not->toBeNull()
        ->and(Feed::due()->count())->toBe(0);
});

test('a feed dies after many failures over a week', function () {
    config(['thenews.fetch.dead_after_failures' => 3]);
    $this->feed->forceFill(['consecutive_failures' => 2, 'last_success_at' => now()->subDays(8)])->save();
    Http::fake(['*' => Http::response('', 503)]);

    refresh($this->feed);

    expect($this->feed->refresh()->health)->toBe(FeedHealth::Dead);
});

test('permanent redirects update the feed url', function () {
    Http::fake([
        'https://blog.example.com/feed.xml' => Http::response('', 301, ['Location' => 'https://blog.example.com/rss']),
        'https://blog.example.com/rss' => Http::response(fixtureBody('feeds/rss2.xml')),
    ]);

    refresh($this->feed);

    expect($this->feed->refresh()->url)->toBe('https://blog.example.com/rss')
        ->and($this->feed->url_hash)->toBe(Feed::hashFor('https://blog.example.com/rss'));
});

test('retry-after postpones the next check', function () {
    Http::fake(['*' => Http::response('', 429, ['Retry-After' => '7200'])]);

    refresh($this->feed);

    expect($this->feed->refresh()->next_check_at->diffInMinutes(now(), absolute: true))->toBeGreaterThanOrEqual(119);
});

test('new subscribers are not given entries twice', function () {
    Http::fake(['*' => Http::response(fixtureBody('feeds/rss2.xml'))]);
    $other = Subscription::factory()->create(['feed_id' => $this->feed->id]);

    refresh($this->feed);
    refresh($this->feed->refresh());

    expect(UserEntry::where('user_id', $other->user_id)->count())->toBe(2)
        ->and(UserEntry::count())->toBe(4);
});

test('items older than the retention window are skipped', function () {
    config(['thenews.entries.retention_days' => 2]);
    $this->travelTo('2026-10-22 12:00:00');
    Http::fake(['*' => Http::response(fixtureBody('feeds/rss2.xml'))]);

    refresh($this->feed);

    expect(Entry::pluck('guid')->all())->toBe(['post-2']);
});

test('older items are kept when a subscriber keeps articles longer', function (string $where) {
    config(['thenews.entries.retention_days' => 2]);
    $this->travelTo('2026-10-22 12:00:00');
    Http::fake(['*' => Http::response(fixtureBody('feeds/rss2.xml'))]);

    if ($where === 'subscription') {
        $this->subscription->update(['retention_days' => 3]);
    } else {
        $this->subscription->user->forceFill(['settings' => ['retention_days' => 3]])->save();
    }

    refresh($this->feed);

    expect(Entry::pluck('guid')->sort()->values()->all())->toBe(['https://blog.example.com/?p=1', 'post-2']);
})->with(['subscription', 'user']);

test('raising a subscription\'s retention fetches the feed again without conditional headers', function () {
    Queue::fake();
    $this->feed->update(['etag' => '"v1"', 'last_modified' => 'Mon, 30 Nov 2026 05:00:00 GMT']);

    $this->subscription->update(['retention_days' => 3650]);

    Queue::assertPushed(FetchFeedJob::class, fn (FetchFeedJob $job) => $job->feedId === $this->feed->id);
    expect($this->feed->fresh())->etag->toBeNull()->last_modified->toBeNull();
});

test('a shorter retention or another change does not fetch again', function () {
    Queue::fake();
    $this->subscription->update(['retention_days' => 30, 'title_override' => 'Anders']);
    $this->subscription->update(['title_override' => 'Noch anders']);

    Queue::assertNotPushed(FetchFeedJob::class);
});

test('youtube shorts are left out when the feed excludes them', function () {
    Http::fake([
        'https://www.youtube.com/feeds/videos.xml?channel_id=UCabcdefghijklmnopqrstuv' => Http::response(fixtureBody('feeds/youtube-channel.xml')),
        'https://www.youtube.com/shorts/shortAAAAAA' => Http::response('', 200),
        'https://www.youtube.com/shorts/videoBBBBBB' => Http::response('', 303, ['Location' => 'https://www.youtube.com/watch?v=videoBBBBBB']),
    ]);
    $feed = Feed::factory()->create([
        'type' => FeedType::YouTube,
        'url' => 'https://www.youtube.com/feeds/videos.xml?channel_id=UCabcdefghijklmnopqrstuv',
        'source_config' => ['exclude_shorts' => true],
    ]);

    app(FeedRefresher::class)->refresh($feed);

    expect($feed->entries()->pluck('title')->all())->toBe(['Ein langes Video'])
        ->and($feed->entries()->sole()->content_html)->toContain('src="https://www.youtube-nocookie.com/embed/videoBBBBBB"');
});

test('scraper feeds are parsed with their selectors', function () {
    Http::fake(['https://stadtwerke.example.org/aktuelles' => Http::response(fixtureBody('html/scraper/news.html'))]);
    $feed = Feed::factory()->create([
        'type' => FeedType::Scraper,
        'url' => 'https://stadtwerke.example.org/aktuelles',
        'source_config' => ['selector_type' => 'css', 'item' => 'article.teaser', 'title' => 'h2'],
    ]);

    app(FeedRefresher::class)->refresh($feed);

    expect($feed->entries()->count())->toBe(2)
        ->and($feed->fresh()->title)->toBe('Stadtwerke – Aktuelles');
});

test('unexpected errors during a fetch back off like any other failure', function (array $headers) {
    Http::fake(['https://robust.example/feed.xml' => Http::response(fixtureBody('feeds/rss2.xml'), 200, $headers)]);
    $feed = Feed::factory()->create(['url' => 'https://robust.example/feed.xml']);
    Subscription::factory()->for($feed)->create();

    app(FeedRefresher::class)->refresh($feed);

    $feed->refresh();
    expect($feed->next_check_at->isFuture())->toBeTrue()
        ->and($feed->etag === null || strlen($feed->etag) <= 255)->toBeTrue();
})->with([
    'junk retry-after' => [['Retry-After' => 'in 2 minutes please']],
    'over-long etag' => [['ETag' => str_repeat('x', 400)]],
]);

test('an exception while ingesting counts as a failed fetch', function () {
    Http::fake(['https://robust.example/feed.xml' => Http::response(fixtureBody('feeds/rss2.xml'))]);
    $feed = Feed::factory()->create(['url' => 'https://robust.example/feed.xml']);
    $this->mock(EntryIngestor::class)
        ->shouldReceive('ingest')->andThrow(new RuntimeException('database hiccup'));

    app(FeedRefresher::class)->refresh($feed);

    $feed->refresh();
    expect($feed->consecutive_failures)->toBe(1)
        ->and($feed->last_error)->toContain('database hiccup')
        ->and($feed->next_check_at->isFuture())->toBeTrue();
});

test('a fetch queued twice runs only while the feed is due', function () {
    Http::fake(['https://robust.example/feed.xml' => Http::response(fixtureBody('feeds/rss2.xml'))]);
    $feed = Feed::factory()->create(['url' => 'https://robust.example/feed.xml', 'next_check_at' => null]);

    (new FetchFeedJob($feed->id))->handle(app(FeedRefresher::class));
    (new FetchFeedJob($feed->id))->handle(app(FeedRefresher::class));

    expect($feed->fetchLogs()->count())->toBe(1);
});
