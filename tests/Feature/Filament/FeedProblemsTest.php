<?php

use App\Enums\FeedHealth;
use App\Filament\Resources\Subscriptions\Pages\ListSubscriptions;
use App\Jobs\FetchFeedJob;
use App\Models\Feed;
use App\Models\Folder;
use App\Models\Subscription;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function () {
    Queue::fake();
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
});

/** @param  array<string, mixed>  $feed */
function subscribed(User $user, array $feed = [], ?Folder $folder = null): Subscription
{
    $subscription = Subscription::factory()->for($user)->create(['folder_id' => $folder?->id]);
    $subscription->feed->forceFill($feed)->save();

    return $subscription;
}

test('the problems tab lists the own feeds that bring nothing any more, with the reason', function () {
    $fine = subscribed($this->user);
    $shortOutage = subscribed($this->user, ['health' => FeedHealth::Error, 'consecutive_failures' => 3, 'last_success_at' => now()->subHours(4)]);
    $failing = subscribed($this->user, ['consecutive_failures' => 9, 'last_success_at' => '2026-01-02 12:00:00', 'last_error' => 'HTTP 404']);
    $dead = subscribed($this->user, ['health' => FeedHealth::Dead, 'disabled_at' => now()]);
    $foreign = subscribed(User::factory()->create(), ['disabled_at' => now()]);

    Livewire::test(ListSubscriptions::class)
        ->assertCanSeeTableRecords([$fine, $shortOutage, $failing, $dead])
        ->set('activeTab', 'problems')
        ->assertCanSeeTableRecords([$failing, $dead])
        ->assertCanNotSeeTableRecords([$fine, $shortOutage, $foreign])
        ->assertSee('Dieser Feed ist seit dem 02.01.2026 nicht erreichbar.')
        ->assertSee('HTTP 404');
});

test('a feed given up on is fetched again on request', function () {
    $dead = subscribed($this->user, ['health' => FeedHealth::Dead, 'disabled_at' => now(), 'consecutive_failures' => 12]);

    Livewire::test(ListSubscriptions::class, ['activeTab' => 'problems'])
        ->callAction(TestAction::make('fetchNow')->table($dead));

    expect($dead->feed->fresh()->disabled_at)->toBeNull();
    Queue::assertPushed(FetchFeedJob::class, fn (FetchFeedJob $job) => $job->feedId === $dead->feed_id);
});

test('feeds without a folder have a tab, saved links are not among them', function () {
    $filed = subscribed($this->user, folder: Folder::factory()->for($this->user)->create());
    $unfiled = subscribed($this->user);
    $savedLinks = Feed::savedLinksOf($this->user)->subscriptions()->sole();

    Livewire::test(ListSubscriptions::class, ['activeTab' => 'unfiled'])
        ->assertCanSeeTableRecords([$unfiled])
        ->assertCanNotSeeTableRecords([$filed, $savedLinks]);
});

test('only admins change the address of a feed, all subscribers share it', function () {
    $subscription = subscribed($this->user, ['url' => 'https://a.example/feed']);
    $changeUrl = TestAction::make('changeUrl')->table($subscription);

    Livewire::test(ListSubscriptions::class)->assertActionHidden($changeUrl);

    $this->user->forceFill(['is_admin' => true])->save();
    Feed::factory()->create(['url' => 'https://b.example/feed']);

    Livewire::test(ListSubscriptions::class)
        ->callAction($changeUrl, data: ['url' => 'https://b.example/feed'])
        ->assertHasFormErrors(['url']);

    Livewire::test(ListSubscriptions::class)
        ->callAction($changeUrl, data: ['url' => 'https://c.example/feed'])
        ->assertHasNoFormErrors();

    expect($subscription->feed->fresh()->url)->toBe('https://c.example/feed');
    Queue::assertPushed(FetchFeedJob::class, fn (FetchFeedJob $job) => $job->feedId === $subscription->feed_id);
});
