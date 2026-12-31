<?php

use App\Enums\FeedHealth;
use App\Enums\FeedType;
use App\Models\Entry;
use App\Models\Feed;
use App\Models\Folder;
use App\Models\Subscription;
use App\Models\User;

test('guests get 401', function () {
    $this->getJson(route('api.v1.bootstrap'))->assertUnauthorized();
});

test('only the users own folders and subscriptions are returned', function () {
    $user = User::factory()->create();
    $folder = Folder::factory()->for($user)->create(['name' => 'Technik']);
    $subscription = Subscription::factory()->for($user)->create(['folder_id' => $folder->id, 'title_override' => 'Mein Blog']);
    Folder::factory()->create();
    Subscription::factory()->create();

    $this->actingAs($user)
        ->getJson(route('api.v1.bootstrap'))
        ->assertOk()
        ->assertJsonCount(1, 'folders')
        ->assertJsonPath('folders.0.name', 'Technik')
        ->assertJsonCount(1, 'subscriptions')
        ->assertJsonPath('subscriptions.0.id', $subscription->id)
        ->assertJsonPath('subscriptions.0.folder_id', $folder->id)
        ->assertJsonPath('subscriptions.0.title', 'Mein Blog');
});

test('counters ignore read, hidden and unsubscribed entries', function () {
    $user = User::factory()->create();
    $feed = Subscription::factory()->for($user)->create()->feed;
    $otherFeed = Subscription::factory()->for($user)->create()->feed;
    $unsubscribed = Subscription::factory()->create()->feed;

    deliver($user, $feed);
    deliver($user, $feed);
    deliver($user, $feed, state: ['is_read' => true, 'is_starred' => true]);
    deliver($user, $feed, state: ['is_hidden' => true]);
    deliver($user, $otherFeed, state: ['is_read_later' => true]);
    deliver($user, $unsubscribed, state: ['is_starred' => true]);
    deliver(User::factory()->create(), $feed);

    $this->actingAs($user)
        ->getJson(route('api.v1.bootstrap'))
        ->assertOk()
        ->assertJsonCount(2, 'counts.unread')
        ->assertJsonPath("counts.unread.{$feed->id}", 2)
        ->assertJsonPath("counts.unread.{$otherFeed->id}", 1)
        ->assertJsonPath('counts.starred', 2)
        ->assertJsonPath('counts.read_later', 1);
});

test('unread counters are a json object even when empty', function () {
    $body = $this->actingAs(User::factory()->create())->get(route('api.v1.bootstrap'))->getContent();

    expect($body)->toContain('"unread":{}');
});

test('feeds that bring no articles any more are pointed out', function (array $feed, ?int $newestEntryDays, string $state, ?int $sinceDays) {
    $this->freezeSecond();
    $user = User::factory()->create();
    $feed = Feed::factory()->create(array_map(fn (mixed $value) => $value instanceof Closure ? $value() : $value, $feed));
    Subscription::factory()->for($user)->for($feed)->create();
    if ($newestEntryDays !== null) {
        Entry::factory()->for($feed)->create(['published_at' => now()->subDays($newestEntryDays)]);
        Entry::factory()->for($feed)->create(['published_at' => now()->subDays($newestEntryDays + 100)]);
    }

    $this->actingAs($user)
        ->getJson(route('api.v1.bootstrap'))
        ->assertOk()
        ->assertJsonPath('subscriptions.0.delivery.state', $state)
        ->assertJsonPath('subscriptions.0.delivery.since', $sinceDays === null ? null : now()->subDays($sinceDays)->toIso8601ZuluString());
})->with([
    'recent articles' => [['created_at' => fn () => now()->subYear(), 'last_success_at' => fn () => now()], 59, 'ok', null],
    'nothing new for months' => [['created_at' => fn () => now()->subYear(), 'last_success_at' => fn () => now()], 61, 'silent', 61],
    'only old articles from the start' => [['created_at' => fn () => now()->subDays(4), 'last_success_at' => fn () => now()], null, 'silent', null],
    'just subscribed' => [['created_at' => fn () => now(), 'last_success_at' => fn () => now()], null, 'ok', null],
    'a short outage' => [['created_at' => fn () => now()->subYear(), 'consecutive_failures' => 5, 'last_success_at' => fn () => now()->subDays(2)], 2, 'ok', null],
    'a long outage' => [['created_at' => fn () => now()->subYear(), 'consecutive_failures' => 5, 'last_success_at' => fn () => now()->subDays(4)], 4, 'failing', 4],
    'never reachable' => [['created_at' => fn () => now()->subDays(4), 'consecutive_failures' => 5, 'last_success_at' => null], null, 'failing', null],
    'given up' => [['created_at' => fn () => now()->subYear(), 'health' => FeedHealth::Dead, 'disabled_at' => fn () => now(), 'last_success_at' => fn () => now()->subDays(9)], 9, 'failing', 9],
    'given up, but subscribed again' => [['created_at' => fn () => now()->subYear(), 'health' => FeedHealth::Dead, 'last_success_at' => fn () => now()->subDays(9)], 9, 'ok', null],
    'saved links' => [['type' => FeedType::Saved, 'created_at' => fn () => now()->subYear()], 300, 'ok', null],
]);
