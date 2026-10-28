<?php

use App\Models\Feed;
use App\Models\Folder;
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

test('a saved search can be limited to a feed, a folder and a time window', function () {
    $user = User::factory()->create();
    $folder = Folder::factory()->for($user)->create();
    $inFolder = Subscription::factory()->for($user)->create(['folder_id' => $folder->id])->feed;
    $other = Subscription::factory()->for($user)->create()->feed;
    $recent = deliver($user, $inFolder, ['title' => 'Wahl in Berlin', 'published_at' => now()->subDays(2)]);
    deliver($user, $inFolder, ['title' => 'Wahl im Frühjahr', 'published_at' => now()->subDays(40)]);
    deliver($user, $other, ['title' => 'Wahl woanders', 'published_at' => now()->subDay()]);

    $search = SavedSearch::factory()->for($user)->create(['query' => 'Wahl', 'folder_id' => $folder->id, 'max_age_days' => 30]);

    $this->actingAs($user)
        ->getJson(route('api.v1.entries.index', ['view' => 'all', 'saved_search_id' => $search->id]))
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $recent->entry_id);
    $this->getJson(route('api.v1.bootstrap'))->assertJsonPath("counts.saved_searches.{$search->id}", 1);
});

test('the search can be narrowed to a feed and a time window', function () {
    $user = User::factory()->create();
    $feed = Subscription::factory()->for($user)->create()->feed;
    $other = Subscription::factory()->for($user)->create()->feed;
    $hit = deliver($user, $feed, ['title' => 'Bahnstreik heute', 'published_at' => now()->subDay()]);
    deliver($user, $feed, ['title' => 'Bahnstreik damals', 'published_at' => now()->subDays(60)]);
    deliver($user, $other, ['title' => 'Bahnstreik anderswo', 'published_at' => now()->subDay()]);

    $this->actingAs($user)
        ->getJson(route('api.v1.search', ['q' => 'Bahnstreik', 'feed_id' => $feed->id, 'max_age_days' => 30]))
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $hit->entry_id);
});

test('a saved search cannot point at a feed the user does not follow', function () {
    $this->actingAs(User::factory()->create())
        ->postJson(route('api.v1.saved-searches.store'), ['name' => 'X', 'query' => 'wahl', 'feed_id' => Feed::factory()->create()->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('feed_id');
});
