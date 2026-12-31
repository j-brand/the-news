<?php

use App\Filament\Resources\Folders\Pages\ListFolders;
use App\Filament\Resources\Subscriptions\SubscriptionResource;
use App\Filament\Widgets\AttentionOverview;
use App\Filament\Widgets\ReaderOverview;
use App\Models\AiUsage;
use App\Models\Folder;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Ai\LanguageModel;
use App\Services\Cinema\CinemaSettings;
use App\Support\OperationsStatus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\FakeLanguageModel;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
});

test('the overview counts only the users own articles', function () {
    $feed = Subscription::factory()->for($this->user)->create()->feed;
    deliver($this->user, $feed);
    deliver(User::factory()->create(), $feed);

    Livewire::test(ReaderOverview::class)
        ->assertSeeInOrder([__('Unread articles'), '1', __('New in the last 24 hours'), '1']);
});

test('without anything to look after, the overview says so', function () {
    Subscription::factory()->for($this->user)->create();
    // Of no concern to this user: a dead feed of somebody else and the state of the installation.
    Subscription::factory()->create()->feed->forceFill(['disabled_at' => now()])->save();

    Livewire::test(AttentionOverview::class)
        ->assertSee('Alles in Ordnung')
        ->assertDontSee('Scheduler')
        ->assertDontSee('bringt nichts mehr');
});

test('feeds that bring nothing any more are named and linked', function () {
    $subscription = Subscription::factory()->for($this->user)->create(['title_override' => null]);
    $subscription->feed->forceFill(['title' => 'Altes Blog', 'disabled_at' => now()])->save();

    Livewire::test(AttentionOverview::class)
        ->assertSee('1 Feed bringt nichts mehr')
        ->assertSee('Altes Blog')
        ->assertSee(SubscriptionResource::getUrl('index', ['tab' => 'problems']))
        ->assertDontSee('Alles in Ordnung');
});

test('what keeps Claude from working is pointed out', function () {
    Folder::factory()->for($this->user)->create(['ai_enabled' => true]);
    $settings = fn (array $ai) => $this->user->forceFill(['settings' => ['ai' => $ai]])->save();
    $settings(['budget_usd' => 10, 'my_feed_digest' => true]);

    Livewire::test(AttentionOverview::class)
        ->assertSee('Claude kennt deine Interessen noch nicht')
        ->assertSee('Kein Gerät für den Lagebild-Push')
        ->assertDontSee('Monatsbudget');

    $settings(['budget_usd' => 10, 'interests' => 'Linux']);
    $spend = fn (string $usd) => AiUsage::query()->create([
        'user_id' => $this->user->id, 'kind' => 'enrich', 'model' => 'claude-haiku-5-5',
        'input_tokens' => 1, 'output_tokens' => 1, 'cost_usd' => $usd,
    ]);

    $spend('8.00');
    Livewire::test(AttentionOverview::class)
        ->assertSee('Das Monatsbudget für Claude ist fast aufgebraucht')
        ->assertDontSee('Claude kennt deine Interessen noch nicht')
        ->assertDontSee('Kein Gerät für den Lagebild-Push');

    $spend('2.00');
    Livewire::test(AttentionOverview::class)->assertSee('Das Monatsbudget für Claude ist aufgebraucht');
});

test('admins also see when the background work stalls', function () {
    $this->user->forceFill(['is_admin' => true])->save();
    Livewire::test(AttentionOverview::class)->assertSee('Der Scheduler läuft nicht');

    Cache::put(OperationsStatus::HEARTBEAT_KEY, now()->toIso8601String());
    DB::table('failed_jobs')->insert([
        'uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'fetch',
        'payload' => '{}', 'exception' => 'x', 'failed_at' => now(),
    ]);
    DB::table('jobs')->insert([
        'queue' => 'fetch', 'payload' => '{}', 'attempts' => 0,
        'available_at' => now()->subMinutes(11)->timestamp, 'created_at' => now()->timestamp,
    ]);

    Livewire::test(AttentionOverview::class)
        ->assertDontSee('Der Scheduler läuft nicht')
        ->assertSee('1 Job ist in den letzten 24 Stunden fehlgeschlagen')
        ->assertSee('Jobs warten seit mehr als zehn Minuten');
});

test('the folder table switches Claude, my feed and digests, only for the own folders', function () {
    $folder = Folder::factory()->for($this->user)->create(['ai_enabled' => false, 'in_my_feed' => true, 'digest_enabled' => false]);
    $foreign = Folder::factory()->create(['ai_enabled' => false]);

    $table = Livewire::test(ListFolders::class)
        // My feed holds only rated articles.
        ->assertTableColumnExists('in_my_feed', fn ($column) => $column->isDisabled(), $folder)
        ->call('updateTableColumnState', 'in_my_feed', (string) $folder->id, false)
        ->call('updateTableColumnState', 'digest_enabled', (string) $folder->id, true)
        ->call('updateTableColumnState', 'ai_enabled', (string) $folder->id, true)
        ->call('updateTableColumnState', 'ai_enabled', (string) $foreign->id, true);

    expect($folder->fresh())->ai_enabled->toBeTrue()->digest_enabled->toBeTrue()->in_my_feed->toBeTrue()
        ->and($foreign->fresh()->ai_enabled)->toBeFalse();

    $table->call('updateTableColumnState', 'in_my_feed', (string) $folder->id, false);
    expect($folder->fresh()->in_my_feed)->toBeFalse();
});

test('without an API key the folder table has no switches for Claude', function () {
    $this->app->instance(LanguageModel::class, new FakeLanguageModel(available: false));

    Livewire::test(ListFolders::class)
        ->assertTableColumnHidden('ai_enabled')
        ->assertTableColumnHidden('in_my_feed')
        ->assertTableColumnHidden('digest_enabled');
});

test('a cinema source that has not answered for two days is pointed out', function () {
    config(['thenews.cinema.url' => 'https://kino.example']);
    $this->user->forceFill(['is_admin' => true])->save();
    app(CinemaSettings::class)->markUpdated(CinemaSettings::PROGRAM);
    app(CinemaSettings::class)->markUpdated(CinemaSettings::RELEASES);

    Livewire::test(AttentionOverview::class)->assertDontSee('veraltet');

    $this->travel(49)->hours();
    app(CinemaSettings::class)->markUpdated(CinemaSettings::RELEASES);

    Livewire::test(AttentionOverview::class)
        ->assertSee('Das Kinoprogramm ist veraltet')
        ->assertDontSee('Die Kinostarts sind veraltet');
});
