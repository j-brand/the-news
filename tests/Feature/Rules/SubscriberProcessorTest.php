<?php

use App\Jobs\SendEntryNotifications;
use App\Models\Entry;
use App\Models\Feed;
use App\Models\Folder;
use App\Models\Rule;
use App\Models\Subscription;
use App\Models\User;
use App\Models\UserEntry;
use App\Services\Feeds\Parsing\ParsedFeed;
use App\Services\Feeds\Parsing\ParsedItem;
use App\Services\Ingest\EntryIngestor;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Queue;

beforeEach(fn () => Queue::fake());

/**
 * Ingests items into the feed and returns the user's row per entry title.
 *
 * @param  list<array{0: string, 1?: string}>  $items  [title, url]
 * @return Collection<string, UserEntry>
 */
function ingestFor(User $user, Feed $feed, array $items): Collection
{
    app(EntryIngestor::class)->ingest($feed, new ParsedFeed(title: 'Feed', siteUrl: null, items: array_map(
        fn (array $item) => new ParsedItem(
            guid: $item[1] ?? 'urn:'.$item[0],
            url: $item[1] ?? 'https://example.org/'.md5($item[0]),
            title: $item[0],
            contentHtml: '<p>'.$item[0].'</p>',
            publishedAt: now()->toImmutable(),
        ),
        $items,
    )));

    return UserEntry::query()->where('user_id', $user->id)->with('entry')->get()
        ->keyBy(fn (UserEntry $row) => $row->entry->title);
}

test('filters hide entries before rules see them', function () {
    $subscription = Subscription::factory()->create();
    $user = $subscription->user;
    Rule::factory()->for($user)->filter()->matching('title', 'contains', 'Werbung')->create();
    Rule::factory()->for($user)->matching('title', 'contains', 'Werbung')->doing([['type' => 'notify_webpush']])->create();

    $rows = ingestFor($user, $subscription->feed, [['Werbung: Jetzt kaufen'], ['Echte Nachricht']]);

    expect($rows['Werbung: Jetzt kaufen']->is_hidden)->toBeTrue()
        ->and($rows['Werbung: Jetzt kaufen']->hidden_reason)->toBe('filter')
        ->and($rows['Echte Nachricht']->is_hidden)->toBeFalse();
    Queue::assertNotPushed(SendEntryNotifications::class);
});

test('rules apply their actions, tag entries and count matches', function () {
    $subscription = Subscription::factory()->create();
    $user = $subscription->user;
    $rule = Rule::factory()->for($user)->matching('title', 'contains', 'KI')
        ->doing([['type' => 'star'], ['type' => 'read_later'], ['type' => 'tag', 'tag' => 'KI']])
        ->create();

    $rows = ingestFor($user, $subscription->feed, [['KI im Alltag'], ['Wetter']]);

    $match = $rows['KI im Alltag'];
    expect($match->is_starred)->toBeTrue()
        ->and($match->is_read_later)->toBeTrue()
        ->and($match->starred_changed_at)->not->toBeNull()
        ->and($user->tags()->sole()->name)->toBe('KI')
        ->and($rows['Wetter']->is_starred)->toBeFalse()
        ->and($rule->fresh()->match_count)->toBe(1);
    $this->assertDatabaseHas('entry_tag', ['entry_id' => $match->entry_id, 'user_id' => $user->id, 'source' => 'rule']);
});

test('stop processing ends the run after a matching rule', function () {
    $subscription = Subscription::factory()->create();
    $user = $subscription->user;
    Rule::factory()->for($user)->matching('title', 'contains', 'KI')->doing([['type' => 'star']])->create(['position' => 1, 'stop_processing' => true]);
    Rule::factory()->for($user)->matching('title', 'contains', 'KI')->doing([['type' => 'mark_read']])->create(['position' => 2]);

    $rows = ingestFor($user, $subscription->feed, [['KI im Alltag']]);

    expect($rows['KI im Alltag']->is_starred)->toBeTrue()
        ->and($rows['KI im Alltag']->is_read)->toBeFalse();
});

test('a filter cannot use actions reserved for rules', function () {
    $subscription = Subscription::factory()->create();
    $user = $subscription->user;
    Rule::factory()->for($user)->filter()->matching('title', 'contains', 'KI')->doing([['type' => 'star']])->create();

    $rows = ingestFor($user, $subscription->feed, [['KI im Alltag']]);

    expect($rows['KI im Alltag']->is_starred)->toBeFalse();
});

test('an article already received from another feed is hidden as duplicate', function () {
    $user = User::factory()->create();
    $first = Subscription::factory()->for($user)->create()->feed;
    $second = Subscription::factory()->for($user)->create()->feed;

    ingestFor($user, $first, [['Original', 'https://news.example.org/artikel-1']]);
    $rows = ingestFor($user, $second, [['Kopie', 'https://news.example.org/artikel-1'], ['Anderes', 'https://news.example.org/artikel-2']]);

    expect($rows['Kopie']->is_hidden)->toBeTrue()
        ->and($rows['Kopie']->hidden_reason)->toBe('duplicate')
        ->and($rows['Kopie']->duplicate_of_entry_id)->toBe($rows['Original']->entry_id)
        ->and($rows['Anderes']->is_hidden)->toBeFalse();
});

test('duplicates by title are found within the time window when enabled', function (bool $byTitle, bool $hidden) {
    $user = User::factory()->create(['settings' => ['duplicates' => ['by_title' => $byTitle]]]);
    $first = Subscription::factory()->for($user)->create()->feed;
    $second = Subscription::factory()->for($user)->create()->feed;

    ingestFor($user, $first, [['Bahn streikt am Montag!']]);
    $rows = ingestFor($user, $second, [['bahn streikt am montag']]);

    expect($rows['bahn streikt am montag']->is_hidden)->toBe($hidden);
})->with(['title matching on' => [true, true], 'title matching off' => [false, false]]);

test('duplicates can be marked as read instead of hidden, or not detected at all', function (array $settings, bool $hidden, bool $read) {
    $user = User::factory()->create(['settings' => ['duplicates' => $settings]]);
    $first = Subscription::factory()->for($user)->create()->feed;
    $second = Subscription::factory()->for($user)->create()->feed;

    ingestFor($user, $first, [['Original', 'https://news.example.org/a']]);
    $rows = ingestFor($user, $second, [['Kopie', 'https://news.example.org/a']]);

    expect($rows['Kopie']->is_hidden)->toBe($hidden)
        ->and($rows['Kopie']->is_read)->toBe($read);
})->with([
    'mark as read' => [['action' => 'mark_read'], false, true],
    'disabled' => [['enabled' => false], false, false],
]);

test('matches of one fetch are bundled into one notification job per channel', function () {
    $subscription = Subscription::factory()->create();
    $user = $subscription->user;
    Rule::factory()->for($user)->matching('title', 'contains', 'Eilmeldung')
        ->doing([['type' => 'notify_webpush'], ['type' => 'notify_telegram']])->create();

    ingestFor($user, $subscription->feed, [['Eilmeldung 1'], ['Eilmeldung 2'], ['Sport']]);

    $ids = Entry::query()->where('title', 'like', 'Eilmeldung%')->pluck('id')->sort()->values()->all();
    Queue::assertPushed(SendEntryNotifications::class, 2);
    Queue::assertPushed(fn (SendEntryNotifications $job) => $job->channel === 'webpush'
        && $job->userId === $user->id
        && collect($job->entryIds)->sort()->values()->all() === $ids);
});

test('entries backfilled for a new subscriber run through rules without notifications', function () {
    $feed = Feed::factory()->create();
    ingestFor(Subscription::factory()->for($feed)->create()->user, $feed, [['Eilmeldung alt']]);
    Queue::fake();
    $user = User::factory()->create();
    Rule::factory()->for($user)->matching('title', 'contains', 'Eilmeldung')
        ->doing([['type' => 'star'], ['type' => 'notify_webpush']])->create();

    app(EntryIngestor::class)->backfill(Subscription::factory()->for($user)->for($feed)->create(), 10);

    expect(UserEntry::query()->where('user_id', $user->id)->sole()->is_starred)->toBeTrue();
    Queue::assertNotPushed(SendEntryNotifications::class);
});

test('rules on Claude\'s rating wait for the rating in folders with AI, elsewhere they run at delivery', function () {
    $user = User::factory()->create();
    $rated = Subscription::factory()->for($user)->create(['folder_id' => Folder::factory()->for($user)->create(['ai_enabled' => true])->id]);
    $plain = Subscription::factory()->for($user)->create();
    // Matches by title alone, or by relevance once rated.
    Rule::factory()->for($user)->create([
        'conditions' => ['match' => 'any', 'groups' => [
            ['match' => 'all', 'conditions' => [['field' => 'title', 'operator' => 'contains', 'value' => 'Eilmeldung']]],
            ['match' => 'all', 'conditions' => [['field' => 'relevance', 'operator' => 'gte', 'value' => 3]]],
        ]],
        'actions' => [['type' => 'star']],
    ]);

    $waiting = ingestFor($user, $rated->feed, [['Eilmeldung: Bewertet']]);
    $now = ingestFor($user, $plain->feed, [['Eilmeldung: Sofort']]);

    expect($waiting['Eilmeldung: Bewertet']->is_starred)->toBeFalse()
        ->and($now['Eilmeldung: Sofort']->is_starred)->toBeTrue();
});
