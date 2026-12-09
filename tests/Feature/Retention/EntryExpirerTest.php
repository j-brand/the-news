<?php

use App\Filament\Pages\Settings;
use App\Filament\Resources\Folders\Pages\ListFolders;
use App\Filament\Resources\Subscriptions\Pages\ListSubscriptions;
use App\Models\Feed;
use App\Models\Folder;
use App\Models\Subscription;
use App\Models\User;
use App\Models\UserEntry;
use App\Services\Retention\EntryExpirer;
use App\Support\Postgres;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/** A row that reached the user the given number of hours ago. */
function arrived(User $user, Feed $feed, int $hoursAgo, array $state = []): UserEntry
{
    return deliver($user, $feed, [], ['created_at' => now()->subHours($hoursAgo), ...$state]);
}

function isRead(UserEntry $row): bool
{
    return (bool) $row->fresh()?->is_read;
}

test('unread rows past the expiry are marked as read, recent ones stay unread', function () {
    $user = User::factory()->create(['settings' => ['expire_hours' => 24]]);
    $feed = Subscription::factory()->for($user)->create()->feed;
    $old = arrived($user, $feed, 30);
    $recent = arrived($user, $feed, 5);

    $this->artisan('entries:expire')->assertSuccessful();

    expect(isRead($old))->toBeTrue()
        ->and($old->fresh()->read_changed_at)->not->toBeNull()
        ->and(isRead($recent))->toBeFalse();
});

test('the subscription wins over the folder, the folder over the user default', function () {
    $user = User::factory()->create(['settings' => ['expire_hours' => 168]]);
    $folder = Folder::factory()->for($user)->create(['expire_hours' => 6]);
    $inFolder = Subscription::factory()->for($user)->create(['folder_id' => $folder->id])->feed;
    $ownValue = Subscription::factory()->for($user)->create(['folder_id' => $folder->id, 'expire_hours' => 48])->feed;
    $never = Subscription::factory()->for($user)->create(['folder_id' => $folder->id, 'expire_hours' => 0])->feed;
    $byUser = Subscription::factory()->for($user)->create()->feed;

    $folderRow = arrived($user, $inFolder, 10);
    $ownRow = arrived($user, $ownValue, 10);
    $neverRow = arrived($user, $never, 1000);
    $userRow = arrived($user, $byUser, 100);

    app(EntryExpirer::class)->expire();

    expect(isRead($folderRow))->toBeTrue()
        ->and(isRead($ownRow))->toBeFalse()
        ->and(isRead($neverRow))->toBeFalse()
        ->and(isRead($userRow))->toBeFalse();
});

test('nothing expires without any setting', function () {
    $user = User::factory()->create();
    $row = arrived($user, Subscription::factory()->for($user)->create()->feed, 5000);

    app(EntryExpirer::class)->expire();

    expect(isRead($row))->toBeFalse();
});

test('starred, read-later and hidden rows never expire', function () {
    $user = User::factory()->create(['settings' => ['expire_hours' => 6]]);
    $feed = Subscription::factory()->for($user)->create()->feed;
    $starred = arrived($user, $feed, 10, ['is_starred' => true]);
    $later = arrived($user, $feed, 10, ['is_read_later' => true]);
    $hidden = arrived($user, $feed, 10, ['is_hidden' => true, 'hidden_reason' => 'filter']);

    app(EntryExpirer::class)->expire();

    expect(isRead($starred))->toBeFalse()
        ->and(isRead($later))->toBeFalse()
        ->and(isRead($hidden))->toBeFalse();
});

test('marking an article unread starts a fresh period', function () {
    $user = User::factory()->create(['settings' => ['expire_hours' => 6]]);
    $feed = Subscription::factory()->for($user)->create()->feed;
    $row = arrived($user, $feed, 10, ['read_changed_at' => Postgres::timestamp(now()->subHour())]);

    app(EntryExpirer::class)->expire();

    expect(isRead($row))->toBeFalse();
});

test('other users are not affected by someone elses expiry', function () {
    $short = User::factory()->create(['settings' => ['expire_hours' => 6]]);
    $feed = Subscription::factory()->for($short)->create()->feed;
    $other = Subscription::factory()->for($feed)->create()->user;
    $mine = arrived($short, $feed, 10);
    $theirs = arrived($other, $feed, 10);

    app(EntryExpirer::class)->expire();

    expect(isRead($mine))->toBeTrue()
        ->and(isRead($theirs))->toBeFalse();
});

test('expired rows reach offline clients with the next sync', function () {
    $user = User::factory()->create(['settings' => ['expire_hours' => 6]]);
    $feed = Subscription::factory()->for($user)->create()->feed;
    $row = arrived($user, $feed, 10);
    $cursor = DB::selectOne('SELECT pg_current_xact_id()::text AS id')->id;

    app(EntryExpirer::class)->expire();

    $this->actingAs($user)
        ->getJson(route('api.v1.sync', ['cursor' => $cursor]))
        ->assertOk()
        ->assertJsonPath('states.0.id', $row->entry_id)
        ->assertJsonPath('states.0.is_read', true);
});

test('the expiry can be set for the user, a folder and a feed', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    $folder = Folder::factory()->for($user)->create();
    $subscription = Subscription::factory()->for($user)->create();

    Livewire::test(Settings::class)
        ->fillForm(['expire_hours' => 24])
        ->call('save')
        ->assertHasNoFormErrors();

    Livewire::test(ListFolders::class)
        ->callAction(TestAction::make('edit')->table($folder), data: ['expire_hours' => 6])
        ->assertHasNoFormErrors();

    Livewire::test(ListSubscriptions::class)
        ->callAction(TestAction::make('edit')->table($subscription), data: ['expire_hours' => 0])
        ->assertHasNoFormErrors();

    expect($user->fresh()->settings['expire_hours'])->toBe(24)
        ->and($folder->fresh()->expire_hours)->toBe(6)
        ->and($subscription->fresh()->expire_hours)->toBe(0);
});
