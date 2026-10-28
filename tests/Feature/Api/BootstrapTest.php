<?php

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
