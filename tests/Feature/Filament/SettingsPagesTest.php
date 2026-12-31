<?php

use App\Filament\Pages\DevicesAndTelegram;
use App\Filament\Pages\Digests;
use App\Filament\Pages\Duplicates;
use App\Filament\Pages\General;
use App\Filament\Pages\Highlights;
use App\Filament\Pages\Interests;
use App\Filament\Pages\ModelsAndBudget;
use App\Models\AiUsage;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Ai\LanguageModel;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Support\FakeLanguageModel;

beforeEach(function () {
    $this->user = User::factory()->create(['telegram_chat_id' => '42']);
    $feed = Subscription::factory()->for($this->user)->create()->feed;
    $this->user->forceFill(['settings' => [
        'retention_days' => 100,
        'expire_hours' => 24,
        'highlights' => [['term' => 'Datenschutz', 'color' => '#fbcfe8']],
        'duplicates' => ['enabled' => false, 'by_title' => true, 'window_hours' => 12, 'action' => 'mark_read'],
        'feed_search' => false,
        'ai' => [
            'interests' => 'Linux',
            'enrich_model' => 'claude-haiku-5-5',
            'digest_model' => 'claude-sonnet-5-5',
            'budget_usd' => 5,
            'digest_times' => ['06:15'],
            'merge_stories' => false,
            'preferred_feeds' => [$feed->id],
            'my_feed_digest' => true,
            'my_feed_digest_push' => false,
        ],
        'from_elsewhere' => 'kept',
    ]])->save();
    $this->actingAs($this->user);
});

dataset('settings pages', [
    General::class, Highlights::class, Duplicates::class, Interests::class,
    Digests::class, ModelsAndBudget::class, DevicesAndTelegram::class,
]);

test('saving a settings page unchanged changes no setting', function (string $page, bool $claudeAvailable) {
    $this->app->instance(LanguageModel::class, new FakeLanguageModel($claudeAvailable));
    $before = $this->user->fresh();

    $this->get($page::getUrl())->assertOk();
    Livewire::test($page)->call('save')->assertHasNoFormErrors();

    expect($this->user->fresh()->settings)->toEqualCanonicalizing($before->settings)
        ->and($this->user->fresh()->telegram_chat_id)->toBe('42');
})->with('settings pages')->with(['with API key' => true, 'without API key' => false]);

test('a preferred source that is no longer subscribed does not block saving', function () {
    $this->user->subscriptions()->delete();

    Livewire::test(Duplicates::class)
        ->fillForm(['window_hours' => 24])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->user->fresh()->duplicateSettings()['window_hours'])->toBe(24)
        ->and($this->user->fresh()->aiSettings()['preferred_feeds'])->toBe([]);
});

test('without an API key the pages about Claude say so and store nothing', function (string $page, array $data) {
    $this->app->instance(LanguageModel::class, new FakeLanguageModel(available: false));
    $before = $this->user->fresh()->settings;

    Livewire::test($page)
        ->assertSee(__('Put a Claude API key into ANTHROPIC_API_KEY to use these features.'))
        ->set('data', $data)
        ->call('save')
        ->assertNotNotified();

    expect($this->user->fresh()->settings)->toBe($before);
})->with([
    [Interests::class, ['interests' => 'Sport']],
    [Digests::class, ['digest_times' => '12:00', 'my_feed_digest' => false]],
    [ModelsAndBudget::class, ['enrich_model' => 'claude-opus-5-5', 'digest_model' => 'claude-opus-5-5', 'budget_usd' => 900]],
]);

test('the spending of this month is shown by purpose, for the own account only', function () {
    $usage = fn (User $user, string $kind, string $cost) => AiUsage::query()->create([
        'user_id' => $user->id, 'kind' => $kind, 'model' => 'claude-haiku-5-5',
        'input_tokens' => 1, 'output_tokens' => 1, 'cost_usd' => $cost,
    ]);
    $usage($this->user, 'enrich', '0.50');
    $usage($this->user, 'enrich', '0.75');
    $usage($this->user, 'digest', '2.00');
    $usage(User::factory()->create(), 'digest', '9.00');
    $usage($this->user, 'digest', '4.00')->forceFill(['created_at' => now()->subMonths(2)])->save();

    Livewire::test(ModelsAndBudget::class)
        ->assertSee('Bewerten und Bündeln: 1,25 $ bei 2 Anfragen')
        ->assertSee('Lagebilder: 2,00 $ bei 1 Anfrage')
        ->assertSee('Zusammen: 3,25 $ von 5,00 $');
});

test('the menu is grouped, entries about the installation are for admins', function (bool $isAdmin, array $sources, array $system) {
    $this->user->forceFill(['is_admin' => $isAdmin])->save();
    $this->get('/admin')->assertOk();

    $menu = collect(Filament::getNavigation())
        ->mapWithKeys(fn ($group) => [(string) $group->getLabel() => collect($group->getItems())->map(fn ($item) => (string) $item->getLabel())->values()->all()]);

    expect($menu->all())->toBe([
        '' => ['Zum Reader', 'Übersicht'],
        'Quellen' => $sources,
        'Claude' => ['Interessen', 'Lagebild', 'Modelle und Budget'],
        'Ordnung' => ['Filter und Regeln', 'Duplikate', 'Gespeicherte Suchen', 'Tags', 'Hervorhebungen'],
        'Benachrichtigungen' => ['Geräte und Telegram'],
        'System' => $system,
    ]);
})->with([
    'admin' => [true, ['Feeds', 'Ordner'], ['Allgemein', 'Import und Export', 'Fehlgeschlagene Jobs']],
    'regular user' => [false, ['Feeds', 'Ordner'], ['Allgemein', 'Import und Export']],
]);

test('the cinema notifications are only offered with a cinema and can be turned off', function () {
    Livewire::test(DevicesAndTelegram::class)->assertDontSee('Push-Nachrichten zu gemerkten Filmen');

    config(['thenews.cinema.url' => 'https://kino.example']);
    Livewire::test(DevicesAndTelegram::class)
        ->assertSee('Push-Nachrichten zu gemerkten Filmen')
        ->fillForm(['cinema_weekly_push' => false])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->user->fresh()->cinemaSettings())->toBe(['watched_push' => true, 'weekly_push' => false])
        ->and($this->user->fresh()->settings['retention_days'])->toBe(100);
});
