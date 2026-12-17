<?php

use App\Models\Subscription;
use App\Models\User;
use App\Models\UserEntry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * Every test runs in one transaction, so all rows share one txid. To simulate
 * rows written by earlier transactions, stamp them with explicit txids
 * (the trigger is disabled; the DDL is rolled back with the test).
 *
 * @param  array<int, UserEntry>  $rows  txid => row
 */
function stampTxids(array $rows): void
{
    DB::statement('ALTER TABLE user_entries DISABLE TRIGGER user_entries_set_txid');

    foreach ($rows as $txid => $row) {
        DB::statement('UPDATE user_entries SET txid = ?::xid8 WHERE id = ?', [$txid, $row->id]);
    }

    DB::statement('ALTER TABLE user_entries ENABLE TRIGGER user_entries_set_txid');
}

/**
 * @return list<int>
 */
function syncedIds(TestResponse $response): array
{
    return collect($response->json('states'))->pluck('id')->sort()->values()->all();
}

test('guests get 401', function () {
    $this->getJson(route('api.v1.sync'))->assertUnauthorized();
});

test('the first sync sends the offline set and the navigation data', function () {
    $user = User::factory()->create();
    $feed = Subscription::factory()->for($user)->create()->feed;
    $unsubscribed = Subscription::factory()->create()->feed;

    $kept = [
        deliver($user, $feed),
        deliver($user, $unsubscribed, state: ['is_starred' => true, 'is_read' => true]),
        deliver($user, $unsubscribed, state: ['is_read_later' => true]),
        deliver($user, $feed, state: ['is_read' => true, 'read_changed_at' => now()->subDay()]),
    ];
    deliver($user, $feed, state: ['is_hidden' => true]);
    deliver($user, $feed, state: ['is_read' => true, 'read_changed_at' => now()->subDays(30)]);
    deliver($user, $unsubscribed);
    deliver(User::factory()->create(), $feed);

    $response = $this->actingAs($user)->getJson(route('api.v1.sync'))->assertOk();

    expect(syncedIds($response))->toBe(collect($kept)->pluck('entry_id')->sort()->values()->all())
        ->and($response->json('next_page'))->toBeNull()
        ->and($response->json('cursor'))->toMatch('/^\d+$/')
        ->and($response->json('high_water_mark'))->toBe(UserEntry::max('id'))
        ->and($response->json('bootstrap.subscriptions'))->toHaveCount(1)
        ->and(collect($response->json('states'))->every(fn (array $s) => $s['offline'] === true))->toBeTrue();
});

test('the first sync keeps only the newest unread entries within the limit', function () {
    config(['thenews.offline.unread_limit' => 2]);
    $user = User::factory()->create();
    $feed = Subscription::factory()->for($user)->create()->feed;
    deliver($user, $feed, ['published_at' => now()->subHours(3)]);
    $newer = deliver($user, $feed, ['published_at' => now()->subHours(2)]);
    $newest = deliver($user, $feed, ['published_at' => now()->subHour()]);

    $response = $this->actingAs($user)->getJson(route('api.v1.sync'));

    expect(syncedIds($response))->toBe(collect([$newer, $newest])->pluck('entry_id')->sort()->values()->all());
});

test('an incremental sync sends only rows written since the cursor', function () {
    $user = User::factory()->create();
    $feed = Subscription::factory()->for($user)->create()->feed;
    $unchanged = deliver($user, $feed);
    $markedRead = deliver($user, $feed, state: ['is_read' => true, 'read_changed_at' => now()]);
    $hidden = deliver($user, $feed, state: ['is_hidden' => true]);
    stampTxids([100 => $unchanged, 200 => $markedRead, 201 => $hidden]);

    $response = $this->actingAs($user)
        ->getJson(route('api.v1.sync', ['cursor' => '150']))
        ->assertOk();

    $states = collect($response->json('states'))->keyBy('id');
    expect($states->keys()->sort()->values()->all())->toBe([$markedRead->entry_id, $hidden->entry_id])
        ->and($states[$markedRead->entry_id]['is_read'])->toBeTrue()
        ->and($states[$markedRead->entry_id]['offline'])->toBeTrue()
        ->and($states[$hidden->entry_id]['offline'])->toBeFalse();
});

test('a verdict reaches the other devices with the next sync', function () {
    $user = User::factory()->create();
    $feed = Subscription::factory()->for($user)->create()->feed;
    $judged = deliver($user, $feed, state: ['relevance' => 2, 'enriched_at' => now()]);
    $unchanged = deliver($user, $feed);
    stampTxids([100 => $judged, 101 => $unchanged]);

    $this->actingAs($user)->postJson(route('api.v1.mutations'), [
        'client_now' => now()->toIso8601ZuluString('millisecond'),
        'mutations' => [[
            'id' => (string) Str::uuid(),
            'type' => 'entry.feedback',
            'client_ts' => now()->toIso8601ZuluString('millisecond'),
            'entry_id' => $judged->entry_id,
            'feedback' => -1,
        ]],
    ])->assertOk();

    $response = $this->getJson(route('api.v1.sync', ['cursor' => '150']))->assertOk();

    expect(syncedIds($response))->toBe([$judged->entry_id])
        ->and($response->json('states.0.feedback'))->toBe(-1);
});

test('pages chain without gaps and keep the cursor of the first page', function () {
    config(['thenews.offline.sync_page_size' => 2]);
    $user = User::factory()->create();
    $feed = Subscription::factory()->for($user)->create()->feed;
    $delivered = collect(range(1, 5))->map(fn () => deliver($user, $feed));

    $this->actingAs($user);
    $first = $this->getJson(route('api.v1.sync'))->assertOk();
    $seen = syncedIds($first);
    $page = $first->json('next_page');
    expect($first->json('bootstrap'))->toBeNull();

    while ($page !== null) {
        $next = $this->getJson(route('api.v1.sync', ['page' => $page]))->assertOk();
        expect($next->json('cursor'))->toBe($first->json('cursor'))
            ->and($next->json('high_water_mark'))->toBe($first->json('high_water_mark'));
        $seen = [...$seen, ...syncedIds($next)];
        $page = $next->json('next_page');
    }

    expect($next->json('bootstrap'))->not->toBeNull()
        ->and(collect($seen)->sort()->values()->all())->toBe($delivered->pluck('entry_id')->sort()->values()->all());
});

test('a malformed cursor returns 422', function () {
    $this->actingAs(User::factory()->create())
        ->getJson(route('api.v1.sync', ['cursor' => "1'; DROP TABLE users; --"]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('cursor');
});
