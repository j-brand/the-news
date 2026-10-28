<?php

use App\Enums\FeedHealth;
use App\Filament\Resources\FeedHealth\Pages\ListFeedHealth;
use App\Filament\Widgets\ReaderOverview;
use App\Jobs\FetchFeedJob;
use App\Models\Feed;
use App\Models\Subscription;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(fn () => Queue::fake());

function admin(): User
{
    $user = User::factory()->create();
    $user->forceFill(['is_admin' => true])->save();

    return $user;
}

test('only admins can open the feed health page', function (bool $isAdmin, int $status) {
    $user = User::factory()->create();
    $user->forceFill(['is_admin' => $isAdmin])->save();

    $this->actingAs($user)->get('/admin/feed-health')->assertStatus($status);
})->with(['admin' => [true, 200], 'regular user' => [false, 403]]);

test('dead feeds come first and can be reactivated', function () {
    $this->actingAs(admin());
    $ok = Feed::factory()->create();
    $dead = Feed::factory()->create();
    $dead->forceFill(['health' => FeedHealth::Dead, 'disabled_at' => now(), 'consecutive_failures' => 12])->save();

    Livewire::test(ListFeedHealth::class)
        ->assertCanSeeTableRecords([$dead, $ok], inOrder: true)
        ->callAction(TestAction::make('reactivate')->table($dead));

    $dead->refresh();
    expect($dead->disabled_at)->toBeNull()
        ->and($dead->health)->toBe(FeedHealth::Ok)
        ->and($dead->consecutive_failures)->toBe(0);
    Queue::assertPushed(FetchFeedJob::class, fn (FetchFeedJob $job) => $job->feedId === $dead->id);
});

test('changing the address refuses one another feed already uses', function () {
    $this->actingAs(admin());
    $feed = Feed::factory()->create(['url' => 'https://a.example/feed']);
    Feed::factory()->create(['url' => 'https://b.example/feed']);

    Livewire::test(ListFeedHealth::class)
        ->callAction(TestAction::make('changeUrl')->table($feed), data: ['url' => 'https://b.example/feed'])
        ->assertHasFormErrors(['url']);

    Livewire::test(ListFeedHealth::class)
        ->callAction(TestAction::make('changeUrl')->table($feed), data: ['url' => 'https://c.example/feed'])
        ->assertHasNoFormErrors();

    expect($feed->fresh()->url)->toBe('https://c.example/feed');
});

test('the dashboard counts only the users own feeds and articles', function () {
    $user = User::factory()->create();
    $mine = Subscription::factory()->for($user)->create()->feed;
    $mine->forceFill(['health' => FeedHealth::Error])->save();
    Feed::factory()->create()->forceFill(['health' => FeedHealth::Dead])->save();
    deliver($user, $mine);
    deliver(User::factory()->create(), $mine);

    $this->actingAs($user);

    Livewire::test(ReaderOverview::class)
        ->assertSeeInOrder([__('Unread articles'), '1', __('New in the last 24 hours'), '1', __('Feeds with problems'), '1']);
});
