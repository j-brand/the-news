<?php

use App\Actions\Feeds\ExportOpml;
use App\Actions\Feeds\ImportOpml;
use App\Actions\Feeds\SubscribeToFeed;
use App\Enums\FeedType;
use App\Jobs\FetchFeedJob;
use App\Models\Entry;
use App\Models\Feed;
use App\Models\Folder;
use App\Models\User;
use App\Models\UserEntry;
use Illuminate\Support\Facades\Queue;

beforeEach(fn () => Queue::fake());

test('subscribing creates the feed and queues a fetch', function () {
    $user = User::factory()->create();

    $subscription = app(SubscribeToFeed::class)->handle($user, 'https://Example.com/feed.xml');

    expect($subscription->feed->url)->toBe('https://Example.com/feed.xml')
        ->and($subscription->feed->url_hash)->toBe(Feed::hashFor('https://example.com/feed.xml'));
    Queue::assertPushedOn('fetch', FetchFeedJob::class);
});

test('a second user reuses the feed and gets recent entries', function () {
    $feed = Feed::factory()->create(['last_fetched_at' => now()]);
    Entry::factory()->count(3)->create(['feed_id' => $feed->id]);
    $user = User::factory()->create();

    app(SubscribeToFeed::class)->handle($user, $feed->url);

    expect(Feed::count())->toBe(1)
        ->and(UserEntry::where('user_id', $user->id)->count())->toBe(3);
    Queue::assertNothingPushed();
});

test('subscribing twice is idempotent', function () {
    $user = User::factory()->create();
    app(SubscribeToFeed::class)->handle($user, 'https://example.com/feed');
    app(SubscribeToFeed::class)->handle($user, 'https://example.com/feed');

    expect($user->subscriptions()->count())->toBe(1);
});

test('internal feeds cannot be subscribed', function (Closure $input) {
    $savedLinks = Feed::savedLinksOf(User::factory()->create());
    $user = User::factory()->create();
    [$url, $type] = $input($savedLinks);

    expect(fn () => app(SubscribeToFeed::class)->handle($user, $url, type: $type))
        ->toThrow(InvalidArgumentException::class);
    expect($user->subscriptions()->count())->toBe(0);
})->with([
    'saved links of another user' => [fn (Feed $savedLinks) => [$savedLinks->url, FeedType::Rss]],
    'saved links type' => [fn () => ['https://example.com/feed', FeedType::Saved]],
]);

test('opml import creates top-level folders and flattens nesting', function () {
    $user = User::factory()->create();

    $stats = app(ImportOpml::class)->handle($user, fixtureBody('opml/subscriptions.opml'));

    expect($stats)->toBe(['imported' => 3, 'skipped' => 1, 'folders' => 1]);

    $technik = Folder::where('user_id', $user->id)->where('name', 'Technik')->firstOrFail();
    expect($technik->subscriptions()->count())->toBe(2)
        ->and($user->subscriptions()->whereNull('folder_id')->count())->toBe(1);
});

test('opml export round-trips', function () {
    $user = User::factory()->create();
    app(ImportOpml::class)->handle($user, fixtureBody('opml/subscriptions.opml'));

    $xml = app(ExportOpml::class)->handle($user);

    $other = User::factory()->create();
    $stats = app(ImportOpml::class)->handle($other, $xml);

    expect($stats['imported'])->toBe(3)
        ->and($other->folders()->pluck('name')->all())->toBe(['Technik'])
        ->and($xml)->toContain('xmlUrl="https://www.heise.de/rss/heise-atom.xml"');
});

test('invalid opml is rejected', function () {
    app(ImportOpml::class)->handle(User::factory()->create(), 'not xml');
})->throws(InvalidArgumentException::class);
