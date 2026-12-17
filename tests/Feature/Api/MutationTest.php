<?php

use App\Models\Folder;
use App\Models\Subscription;
use App\Models\User;
use App\Models\UserEntry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

// "Read later" queues a full-text fetch; these tests are about the mutations only.
beforeEach(fn () => Queue::fake());

/**
 * @param  list<array<string, mixed>>  $mutations
 * @return array<string, mixed>
 */
function mutations(array $mutations, ?string $clientNow = null): array
{
    return [
        'client_now' => $clientNow ?? now()->toIso8601ZuluString('millisecond'),
        'mutations' => array_map(fn (array $m) => [
            'id' => (string) Str::uuid(),
            'client_ts' => now()->toIso8601ZuluString('millisecond'),
            ...$m,
        ], $mutations),
    ];
}

function setField(UserEntry $userEntry, string $field, bool $value, array $extra = []): array
{
    return ['type' => 'entry.set', 'entry_id' => $userEntry->entry_id, 'field' => $field, 'value' => $value, ...$extra];
}

test('guests get 401', function () {
    $this->postJson(route('api.v1.mutations'), mutations([]))->assertUnauthorized();
});

test('an empty payload returns 422', function () {
    $this->actingAs(User::factory()->create())
        ->postJson(route('api.v1.mutations'), [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['client_now', 'mutations']);
});

test('entry.set changes the flag and returns fresh counters', function (string $field, string $column) {
    $user = User::factory()->create();
    $feed = Subscription::factory()->for($user)->create()->feed;
    $userEntry = deliver($user, $feed);

    $this->actingAs($user)
        ->postJson(route('api.v1.mutations'), mutations([setField($userEntry, $field, true)]))
        ->assertOk()
        ->assertJsonCount(1, 'applied');

    expect($userEntry->fresh()->{$column})->toBeTrue();
})->with([
    'read' => ['read', 'is_read'],
    'starred' => ['starred', 'is_starred'],
    'read later' => ['read_later', 'is_read_later'],
]);

test('entry.feedback stores the verdict and null takes it back', function () {
    $this->freezeSecond();
    $user = User::factory()->create();
    $userEntry = deliver($user, Subscription::factory()->for($user)->create()->feed);
    $feedback = fn (?int $value, int $secondsAgo): array => [
        'type' => 'entry.feedback',
        'entry_id' => $userEntry->entry_id,
        'feedback' => $value,
        'client_ts' => now()->subSeconds($secondsAgo)->toIso8601ZuluString('millisecond'),
    ];

    $this->actingAs($user)->postJson(route('api.v1.mutations'), mutations([$feedback(-1, 10)]))->assertOk();
    expect($userEntry->fresh()->feedback)->toBe(-1);

    // An older verdict from another device loses.
    $this->postJson(route('api.v1.mutations'), mutations([$feedback(1, 20)]))->assertOk();
    expect($userEntry->fresh()->feedback)->toBe(-1);

    $this->postJson(route('api.v1.mutations'), mutations([$feedback(null, 5)]))->assertOk();
    expect($userEntry->fresh()->feedback)->toBeNull();
});

test('entry.feedback accepts only more or less and leaves other users alone', function () {
    $owner = User::factory()->create();
    $userEntry = deliver($owner, Subscription::factory()->for($owner)->create()->feed);
    $user = User::factory()->create();

    $this->actingAs($user)
        ->postJson(route('api.v1.mutations'), mutations([['type' => 'entry.feedback', 'entry_id' => $userEntry->entry_id, 'feedback' => 2]]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['mutations.0.feedback']);
    $this->postJson(route('api.v1.mutations'), mutations([['type' => 'entry.feedback', 'entry_id' => $userEntry->entry_id]]))
        ->assertUnprocessable();
    $this->postJson(route('api.v1.mutations'), mutations([['type' => 'entry.feedback', 'entry_id' => $userEntry->entry_id, 'feedback' => 1]]))
        ->assertOk();

    expect($userEntry->fresh()->feedback)->toBeNull();
});

test('the response contains counters after the change', function () {
    $user = User::factory()->create();
    $feed = Subscription::factory()->for($user)->create()->feed;
    $userEntry = deliver($user, $feed);
    deliver($user, $feed);

    $this->actingAs($user)
        ->postJson(route('api.v1.mutations'), mutations([setField($userEntry, 'read', true)]))
        ->assertJsonPath("counts.unread.{$feed->id}", 1);
});

test('a replayed mutation id is applied only once', function () {
    $user = User::factory()->create();
    $userEntry = deliver($user, Subscription::factory()->for($user)->create()->feed);
    $payload = mutations([setField($userEntry, 'read', true)]);

    $this->actingAs($user)->postJson(route('api.v1.mutations'), $payload)->assertOk();
    $userEntry->update(['is_read' => false, 'read_changed_at' => null]);

    $this->postJson(route('api.v1.mutations'), $payload)
        ->assertOk()
        ->assertJsonPath('applied', [])
        ->assertJsonPath('skipped', [$payload['mutations'][0]['id']]);

    expect($userEntry->fresh()->is_read)->toBeFalse();
});

test('an older change loses against a newer one', function () {
    $this->freezeSecond();
    $user = User::factory()->create();
    $userEntry = deliver($user, Subscription::factory()->for($user)->create()->feed, state: [
        'is_starred' => true,
        'starred_changed_at' => now(),
    ]);

    $this->actingAs($user)->postJson(route('api.v1.mutations'), mutations([
        setField($userEntry, 'starred', false, ['client_ts' => now()->subMinute()->toIso8601ZuluString('millisecond')]),
    ]))->assertOk();

    expect($userEntry->fresh()->is_starred)->toBeTrue();
});

test('client timestamps are corrected by the clock skew of the device', function () {
    $this->freezeSecond();
    $user = User::factory()->create();
    $userEntry = deliver($user, Subscription::factory()->for($user)->create()->feed, state: [
        'is_starred' => true,
        'starred_changed_at' => now()->subSeconds(10),
    ]);

    // The phone's clock is two hours behind; it unstarred five seconds ago (its time).
    $clientNow = now()->subHours(2);

    $this->actingAs($user)->postJson(route('api.v1.mutations'), mutations([
        setField($userEntry, 'starred', false, ['client_ts' => $clientNow->copy()->subSeconds(5)->toIso8601ZuluString('millisecond')]),
    ], $clientNow->toIso8601ZuluString('millisecond')))->assertOk();

    $fresh = $userEntry->fresh();
    expect($fresh->is_starred)->toBeFalse()
        ->and($fresh->starred_changed_at->equalTo(now()->subSeconds(5)))->toBeTrue();
});

test('entries of other users are left untouched', function () {
    $owner = User::factory()->create();
    $userEntry = deliver($owner, Subscription::factory()->for($owner)->create()->feed);

    $this->actingAs(User::factory()->create())
        ->postJson(route('api.v1.mutations'), mutations([setField($userEntry, 'read', true)]))
        ->assertOk();

    expect($userEntry->fresh()->is_read)->toBeFalse();
});

test('mark all as read stops at the high-water mark', function () {
    $user = User::factory()->create();
    $feed = Subscription::factory()->for($user)->create()->feed;
    $seen = deliver($user, $feed);
    $highWaterMark = $this->actingAs($user)
        ->getJson(route('api.v1.entries.index', ['view' => 'unread']))
        ->json('high_water_mark');
    $arrivedLater = deliver($user, $feed);

    $this->postJson(route('api.v1.mutations'), mutations([
        ['type' => 'entries.mark_read', 'scope' => ['view' => 'unread'], 'max_id' => $highWaterMark],
    ]))->assertOk();

    expect($seen->fresh()->is_read)->toBeTrue()
        ->and($arrivedLater->fresh()->is_read)->toBeFalse();
});

test('mark as read can be limited to older entries', function () {
    $user = User::factory()->create();
    $feed = Subscription::factory()->for($user)->create()->feed;
    $old = deliver($user, $feed, ['published_at' => now()->subDays(3)]);
    $recent = deliver($user, $feed, ['published_at' => now()->subHour()]);

    $this->actingAs($user)->postJson(route('api.v1.mutations'), mutations([
        ['type' => 'entries.mark_read', 'scope' => ['view' => 'all'], 'max_id' => $recent->id, 'older_than_days' => 1],
    ]))->assertOk();

    expect($old->fresh()->is_read)->toBeTrue()
        ->and($recent->fresh()->is_read)->toBeFalse();
});

test('mark as read of a folder leaves other feeds alone', function () {
    $user = User::factory()->create();
    $folder = Folder::factory()->for($user)->create();
    $inFolder = deliver($user, Subscription::factory()->for($user)->create(['folder_id' => $folder->id])->feed);
    $outside = deliver($user, Subscription::factory()->for($user)->create()->feed);

    $this->actingAs($user)->postJson(route('api.v1.mutations'), mutations([
        ['type' => 'entries.mark_read', 'scope' => ['view' => 'all', 'folder_id' => $folder->id], 'max_id' => $outside->id],
    ]))->assertOk();

    expect($inFolder->fresh()->is_read)->toBeTrue()
        ->and($outside->fresh()->is_read)->toBeFalse();
});

test('mark as read of a folder that no longer exists is acknowledged without effect', function () {
    $user = User::factory()->create();
    $userEntry = deliver($user, Subscription::factory()->for($user)->create()->feed);

    $this->actingAs($user)->postJson(route('api.v1.mutations'), mutations([
        ['type' => 'entries.mark_read', 'scope' => ['view' => 'all', 'folder_id' => Folder::factory()->create()->id], 'max_id' => $userEntry->id],
    ]))->assertOk()->assertJsonCount(1, 'applied');

    expect($userEntry->fresh()->is_read)->toBeFalse();
});

test('two changes within the same second keep their order', function () {
    Carbon::setTestNow('2026-10-28 12:00:01.500');
    $user = User::factory()->create();
    $userEntry = deliver($user, Subscription::factory()->for($user)->create()->feed);
    $base = '2026-10-28T12:00:00';

    $this->actingAs($user)->postJson(route('api.v1.mutations'), mutations([
        setField($userEntry, 'read', true, ['client_ts' => "{$base}.200Z"]),
    ], '2026-10-28T12:00:01.500Z'))->assertOk();
    $this->postJson(route('api.v1.mutations'), mutations([
        setField($userEntry, 'read', false, ['client_ts' => "{$base}.900Z"]),
    ], '2026-10-28T12:00:01.500Z'))->assertOk();

    $fresh = $userEntry->fresh();
    expect($fresh->is_read)->toBeFalse()
        ->and($fresh->read_changed_at->format('H:i:s.v'))->toBe('12:00:00.900');
});

test('client timestamps with an offset are stored as the same instant', function () {
    Carbon::setTestNow('2026-10-28 12:00:05');
    $user = User::factory()->create();
    $userEntry = deliver($user, Subscription::factory()->for($user)->create()->feed);

    $this->actingAs($user)->postJson(route('api.v1.mutations'), mutations([
        setField($userEntry, 'starred', true, ['client_ts' => '2026-10-28T13:00:00.000+01:00']),
    ], '2026-10-28T13:00:05.000+01:00'))->assertOk();

    expect($userEntry->fresh()->starred_changed_at->utc()->toIso8601String())->toBe('2026-10-28T12:00:00+00:00');
});

test('changes queued under another account return 409 and are not applied', function () {
    $user = User::factory()->create();
    $userEntry = deliver($user, Subscription::factory()->for($user)->create()->feed);

    $this->actingAs($user)
        ->postJson(route('api.v1.mutations'), [...mutations([setField($userEntry, 'read', true)]), 'user_id' => $user->id + 1])
        ->assertStatus(409)
        ->assertJsonPath('error', 'user_mismatch');

    expect($userEntry->fresh()->is_read)->toBeFalse()
        ->and(DB::table('sync_mutations')->count())->toBe(0);
});
