<?php

use App\Models\Feed;
use App\Models\SavedSearch;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Feeds\Parsing\ParsedFeed;
use App\Services\Feeds\Parsing\ParsedItem;
use App\Services\Ingest\EntryIngestor;

test('saving a search from the reader precomputes its matches and counters', function () {
    $user = User::factory()->create();
    $feed = Subscription::factory()->for($user)->create()->feed;
    $match = deliver($user, $feed, ['title' => 'Neues zur Energiewende']);
    deliver($user, $feed, ['title' => 'Fußball am Wochenende']);

    $id = $this->actingAs($user)
        ->postJson(route('api.v1.saved-searches.store'), ['name' => 'Energie', 'query' => 'energiewende'])
        ->assertCreated()
        ->json('data.id');

    $listed = $this->getJson(route('api.v1.entries.index', ['view' => 'all', 'saved_search_id' => $id]))->json('data');
    expect(collect($listed)->pluck('id')->all())->toBe([$match->entry_id]);

    $this->getJson(route('api.v1.bootstrap'))
        ->assertJsonPath('saved_searches.0.name', 'Energie')
        ->assertJsonPath("counts.saved_searches.{$id}", 1);
});

test('a second search with the same name returns 422', function () {
    $user = User::factory()->create();
    SavedSearch::factory()->for($user)->create(['name' => 'Energie']);

    $this->actingAs($user)
        ->postJson(route('api.v1.saved-searches.store'), ['name' => 'Energie', 'query' => 'strom'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('name');
});

test('newly ingested entries are matched against saved searches', function () {
    $feed = Feed::factory()->create();
    $user = Subscription::factory()->for($feed)->create()->user;
    $search = SavedSearch::factory()->for($user)->create(['query' => 'Raumfahrt']);

    app(EntryIngestor::class)->ingest($feed, new ParsedFeed(title: 'Feed', siteUrl: null, items: [
        new ParsedItem(guid: 'a', url: 'https://example.org/a', title: 'Raumfahrt: Neue Rakete gestartet', contentHtml: '<p>Text</p>', publishedAt: now()->toImmutable()),
        new ParsedItem(guid: 'b', url: 'https://example.org/b', title: 'Kochrezepte', contentHtml: '<p>Text</p>', publishedAt: now()->toImmutable()),
    ]));

    $this->actingAs($user)
        ->getJson(route('api.v1.entries.index', ['view' => 'all', 'saved_search_id' => $search->id]))
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.title', 'Raumfahrt: Neue Rakete gestartet');
});

test('changing the query recomputes the matches', function () {
    $user = User::factory()->create();
    $feed = Subscription::factory()->for($user)->create()->feed;
    deliver($user, $feed, ['title' => 'Bahnstreik angekündigt']);
    $flights = deliver($user, $feed, ['title' => 'Flughafen gesperrt']);
    $search = SavedSearch::factory()->for($user)->create(['query' => 'Bahnstreik']);

    $search->update(['query' => 'Flughafen']);

    $this->actingAs($user)
        ->getJson(route('api.v1.entries.index', ['view' => 'all', 'saved_search_id' => $search->id]))
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $flights->entry_id);
});

test('the sync tells offline clients which saved searches an entry belongs to', function () {
    $user = User::factory()->create();
    $userEntry = deliver($user, Subscription::factory()->for($user)->create()->feed, ['title' => 'Klimagipfel beginnt']);
    $search = SavedSearch::factory()->for($user)->create(['query' => 'Klimagipfel']);

    $this->actingAs($user)
        ->getJson(route('api.v1.sync'))
        ->assertJsonPath('states.0.id', $userEntry->entry_id)
        ->assertJsonPath('states.0.saved_search_ids', [$search->id]);
});

test('a saved search of another user returns 404', function () {
    $this->actingAs(User::factory()->create())
        ->getJson(route('api.v1.entries.index', ['view' => 'all', 'saved_search_id' => SavedSearch::factory()->create()->id]))
        ->assertNotFound();
});
