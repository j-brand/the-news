<?php

use App\Jobs\FetchFullTextJob;
use App\Models\Feed;
use App\Models\Rule;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Feeds\Parsing\ParsedFeed;
use App\Services\Feeds\Parsing\ParsedItem;
use App\Services\FullText\FullTextFetcher;
use App\Services\Ingest\EntryIngestor;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

test('loading the full text stores it and makes offline clients re-pull the content', function () {
    Http::fake(['https://blog.example.org/rss-lesen' => Http::response(fixtureBody('html/fulltext/blog-article.html'))]);
    $user = User::factory()->create();
    $userEntry = deliver($user, Subscription::factory()->for($user)->create()->feed, [
        'url' => 'https://blog.example.org/rss-lesen',
        'content_html' => '<p>Nur ein Anriss.</p>',
    ]);

    $this->actingAs($user)
        ->postJson(route('api.v1.entries.fulltext', $userEntry->entry_id))
        ->assertOk()
        ->assertJsonPath('data.has_full_text', true)
        ->assertJsonPath('data.content_rev', 1);

    $entry = $userEntry->entry->fresh();
    expect($entry->full_status)->toBe('ok')
        ->and($entry->full_plain)->toContain('Mit RSS bestimme ich wieder selbst');
});

test('a page without usable text returns 422 and is marked as failed', function () {
    Http::fake(['https://example.org/teaser' => Http::response('<p>Nur für Abonnenten.</p>')]);
    $user = User::factory()->create();
    $userEntry = deliver($user, Subscription::factory()->for($user)->create()->feed, ['url' => 'https://example.org/teaser']);

    $this->actingAs($user)
        ->postJson(route('api.v1.entries.fulltext', $userEntry->entry_id))
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Der Volltext konnte nicht geladen werden.');

    expect($userEntry->entry->fresh()->full_status)->toBe('failed');
});

test('the full text of an entry of another user returns 404', function () {
    $owner = User::factory()->create();
    $userEntry = deliver($owner, Subscription::factory()->for($owner)->create()->feed);

    $this->actingAs(User::factory()->create())
        ->postJson(route('api.v1.entries.fulltext', $userEntry->entry_id))
        ->assertNotFound();
});

test('new entries of a feed with always-full-text are queued for extraction', function (bool $wantsFullText) {
    Queue::fake();
    $feed = Feed::factory()->create();
    Subscription::factory()->for($feed)->create(['fetch_full_text' => $wantsFullText]);

    app(EntryIngestor::class)->ingest($feed, new ParsedFeed(title: 'Feed', siteUrl: null, items: [
        new ParsedItem(guid: 'a', url: 'https://example.org/a', title: 'A', contentHtml: '<p>Text</p>', publishedAt: now()->toImmutable()),
    ]));

    $wantsFullText
        ? Queue::assertPushedOn('fulltext', FetchFullTextJob::class)
        : Queue::assertNothingPushed();
})->with(['always full text' => true, 'feed content only' => false]);

test('marking an entry read later queues its full text once', function (?string $fullStatus, bool $queued) {
    Queue::fake();
    $user = User::factory()->create();
    $userEntry = deliver($user, Subscription::factory()->for($user)->create()->feed, ['url' => 'https://example.org/a']);
    $userEntry->entry->forceFill(['full_status' => $fullStatus ?? 'none'])->save();

    $this->actingAs($user)->postJson(route('api.v1.mutations'), [
        'client_now' => now()->toIso8601ZuluString('millisecond'),
        'mutations' => [[
            'id' => (string) Str::uuid(),
            'client_ts' => now()->toIso8601ZuluString('millisecond'),
            'type' => 'entry.set',
            'entry_id' => $userEntry->entry_id,
            'field' => 'read_later',
            'value' => true,
        ]],
    ])->assertOk();

    $queued
        ? Queue::assertPushedOn('fulltext', FetchFullTextJob::class)
        : Queue::assertNotPushed(FetchFullTextJob::class);
})->with([
    'no full text yet' => [null, true],
    'already loaded' => ['ok', false],
]);

test('a rule that sets read later queues the full text', function () {
    Queue::fake();
    $feed = Feed::factory()->create();
    $user = Subscription::factory()->for($feed)->create()->user;
    Rule::factory()->for($user)->matching('title', 'contains', 'Lang')->doing([['type' => 'read_later']])->create();

    app(EntryIngestor::class)->ingest($feed, new ParsedFeed(title: 'Feed', siteUrl: null, items: [
        new ParsedItem(guid: 'x', url: 'https://example.org/x', title: 'Langer Bericht', contentHtml: '<p>Text</p>', publishedAt: now()->toImmutable()),
    ]));

    Queue::assertPushedOn('fulltext', FetchFullTextJob::class);
});

test('a saved link gets the page title and a summary from its full text', function () {
    Http::fake(['https://blog.example.org/rss-lesen' => Http::response(fixtureBody('html/fulltext/blog-article.html'))]);
    $user = User::factory()->create();
    $userEntry = deliver($user, Subscription::factory()->for($user)->create()->feed, [
        'url' => 'https://blog.example.org/rss-lesen',
        'title' => 'https://blog.example.org/rss-lesen',
        'content_html' => null,
        'summary' => null,
    ]);

    app(FullTextFetcher::class)->fetch($userEntry->entry);

    $entry = $userEntry->entry->fresh();
    expect($entry->title)->toBe('Warum ich wieder RSS lese')
        ->and($entry->summary)->toStartWith('Vor ein paar Jahren habe ich meinen Feed-Reader');
});
