<?php

use App\Actions\Feeds\SubscribeToFeed;
use App\Models\Entry;
use App\Models\Feed;
use App\Models\Subscription;
use App\Models\Tag;
use App\Models\User;
use App\Models\UserEntry;
use App\Services\Retention\EntryPurger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function oldEntry(User $user, Feed $feed, int $daysAgo, array $state = []): UserEntry
{
    return deliver($user, $feed, ['published_at' => now()->subDays($daysAgo)], $state);
}

test('rows past the default retention are removed, kept ones survive', function () {
    $user = User::factory()->create();
    $feed = Subscription::factory()->for($user)->create()->feed;
    $old = oldEntry($user, $feed, 100);
    $recent = oldEntry($user, $feed, 10);
    $starred = oldEntry($user, $feed, 100, ['is_starred' => true]);
    $later = oldEntry($user, $feed, 100, ['is_read_later' => true]);
    $tagged = oldEntry($user, $feed, 100);
    DB::table('entry_tag')->insert([
        'tag_id' => Tag::query()->create(['user_id' => $user->id, 'name' => 'Archiv'])->id,
        'entry_id' => $tagged->entry_id,
        'user_id' => $user->id,
    ]);

    $this->artisan('entries:purge')->assertSuccessful();

    expect(UserEntry::query()->pluck('id')->sort()->values()->all())
        ->toBe(collect([$recent, $starred, $later, $tagged])->pluck('id')->sort()->values()->all())
        ->and(Entry::query()->whereKey($old->entry_id)->exists())->toBeFalse();
});

test('the retention of a subscription and the users default override the app default', function () {
    $short = User::factory()->create();
    $shortFeed = Subscription::factory()->for($short)->create(['retention_days' => 7])->feed;
    $byUser = User::factory()->create(['settings' => ['retention_days' => 20]]);
    $userFeed = Subscription::factory()->for($byUser)->create()->feed;

    $gone = oldEntry($short, $shortFeed, 10);
    $goneByUser = oldEntry($byUser, $userFeed, 30);
    $keptByUser = oldEntry($byUser, $userFeed, 15);

    app(EntryPurger::class)->purge();

    expect(UserEntry::query()->whereKey($gone->id)->exists())->toBeFalse()
        ->and(UserEntry::query()->whereKey($goneByUser->id)->exists())->toBeFalse()
        ->and(UserEntry::query()->whereKey($keptByUser->id)->exists())->toBeTrue();
});

test('an entry stays as long as the longest retention among its subscribers', function () {
    $feed = Subscription::factory()->create(['retention_days' => 7])->feed;
    $short = $feed->subscriptions()->sole()->user;
    $long = Subscription::factory()->for($feed)->create(['retention_days' => 365])->user;
    $entry = Entry::factory()->for($feed)->create(['published_at' => now()->subDays(100)]);
    UserEntry::factory()->for($short)->for($entry)->create();
    UserEntry::factory()->for($long)->for($entry)->create();

    app(EntryPurger::class)->purge();

    expect(UserEntry::query()->where('entry_id', $entry->id)->pluck('user_id')->all())->toBe([$long->id])
        ->and(Entry::query()->whereKey($entry->id)->exists())->toBeTrue();
});

test('entries nobody received are kept for backfill until the default retention', function () {
    $young = Entry::factory()->create(['published_at' => now()->subDays(10)]);
    $old = Entry::factory()->create(['published_at' => now()->subDays(100)]);

    app(EntryPurger::class)->purge();

    expect(Entry::query()->whereKey($young->id)->exists())->toBeTrue()
        ->and(Entry::query()->whereKey($old->id)->exists())->toBeFalse();
});

test('purged rows reach offline clients as deletions with the next sync', function () {
    $user = User::factory()->create();
    $feed = Subscription::factory()->for($user)->create()->feed;
    $old = oldEntry($user, $feed, 100);
    oldEntry($user, $feed, 1);
    $cursor = DB::selectOne('SELECT pg_current_xact_id()::text AS id')->id;

    app(EntryPurger::class)->purge();

    $this->actingAs($user)
        ->getJson(route('api.v1.sync', ['cursor' => $cursor]))
        ->assertOk()
        ->assertJsonPath('deleted', [$old->entry_id]);
});

test('maintenance removes old logs and sync bookkeeping only', function () {
    $feed = Feed::factory()->create();
    DB::table('feed_fetch_logs')->insert([
        ['feed_id' => $feed->id, 'started_at' => now()->subDays(40), 'result' => 'ok'],
        ['feed_id' => $feed->id, 'started_at' => now()->subDays(5), 'result' => 'ok'],
    ]);
    $user = User::factory()->create();
    DB::table('sync_mutations')->insert([
        ['id' => (string) Str::uuid(), 'user_id' => $user->id, 'applied_at' => now()->subDays(40)],
        ['id' => (string) Str::uuid(), 'user_id' => $user->id, 'applied_at' => now()],
    ]);

    $this->artisan('maintenance:prune')->assertSuccessful();

    expect(DB::table('feed_fetch_logs')->count())->toBe(1)
        ->and(DB::table('sync_mutations')->count())->toBe(1);
});

test('an undated item the feed still lists is not purged and re-created as new', function () {
    $user = User::factory()->create();
    $feed = Subscription::factory()->for($user)->create()->feed;
    $kept = Entry::factory()->for($feed)->create(['guid' => 'urn:immer-da', 'guid_hash' => hash('sha256', 'urn:immer-da'), 'published_at' => now()->subDays(100), 'last_seen_at' => now()->subHours(3)]);

    app(EntryPurger::class)->purge();

    expect(Entry::query()->whereKey($kept->id)->exists())->toBeTrue();
});

test('re-subscribing makes kept entries reach offline clients again', function () {
    $user = User::factory()->create();
    $subscription = Subscription::factory()->for($user)->create();
    $old = deliver($user, $subscription->feed);
    stampOldTxid($old);
    $subscription->delete();

    app(SubscribeToFeed::class)->handle($user, $subscription->feed->url);

    $this->actingAs($user)
        ->getJson(route('api.v1.sync', ['cursor' => '150']))
        ->assertJsonPath('states.0.id', $old->entry_id)
        ->assertJsonPath('states.0.offline', true);
});

function stampOldTxid(UserEntry $row): void
{
    DB::statement('ALTER TABLE user_entries DISABLE TRIGGER user_entries_set_txid');
    DB::statement("UPDATE user_entries SET txid = '100'::xid8 WHERE id = ?", [$row->id]);
    DB::statement('ALTER TABLE user_entries ENABLE TRIGGER user_entries_set_txid');
}
