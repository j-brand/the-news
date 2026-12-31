<?php

use App\Enums\RuleKind;
use App\Filament\Pages\DevicesAndTelegram;
use App\Filament\Pages\Duplicates;
use App\Filament\Pages\General;
use App\Filament\Pages\Highlights;
use App\Filament\Resources\Rules\Pages\ListRules;
use App\Models\Rule;
use App\Models\Subscription;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Repeater;
use Livewire\Livewire;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
});

/**
 * @return array<string, mixed>
 */
function ruleFormData(string $operator = 'contains', string $value = 'KI', string $action = 'star'): array
{
    return [
        'name' => 'KI-Artikel',
        'enabled' => true,
        'conditions' => ['match' => 'all', 'groups' => [
            ['match' => 'all', 'conditions' => [['field' => 'title', 'operator' => $operator, 'value' => $value]]],
        ]],
        'actions' => [['type' => $action]],
    ];
}

test('rules and filters only show the users own records of their kind', function () {
    $rule = Rule::factory()->for($this->user)->create();
    $filter = Rule::factory()->for($this->user)->filter()->create();
    $foreign = Rule::factory()->create();

    Livewire::test(ListRules::class, ['activeTab' => 'rule'])
        ->assertCanSeeTableRecords([$rule])
        ->assertCanNotSeeTableRecords([$filter, $foreign]);
    Livewire::test(ListRules::class, ['activeTab' => 'filter'])
        ->assertCanSeeTableRecords([$filter])
        ->assertCanNotSeeTableRecords([$rule, $foreign]);
});

test('a new rule is stored as condition tree for the current user', function () {
    $undo = Repeater::fake();

    Livewire::test(ListRules::class, ['activeTab' => 'rule'])
        ->callAction('create', data: ruleFormData())
        ->assertHasNoFormErrors();

    $undo();
    $rule = Rule::query()->sole();
    expect($rule->user_id)->toBe($this->user->id)
        ->and($rule->kind)->toBe(RuleKind::Rule)
        // jsonb reorders object keys, so compare without key order.
        ->and($rule->conditions)->toEqual(['match' => 'all', 'groups' => [
            ['match' => 'all', 'conditions' => [['field' => 'title', 'operator' => 'contains', 'value' => 'KI']]],
        ]])
        ->and($rule->actions)->toBe([['type' => 'star']]);
});

test('an invalid regular expression is rejected', function () {
    $undo = Repeater::fake();

    Livewire::test(ListRules::class, ['activeTab' => 'rule'])
        ->callAction('create', data: ruleFormData('regex', '(unclosed'))
        ->assertHasFormErrors(['conditions.groups.0.conditions.0.value']);

    $undo();
    expect(Rule::query()->count())->toBe(0);
});

test('filters offer only actions that remove articles from view', function () {
    $undo = Repeater::fake();

    Livewire::test(ListRules::class, ['activeTab' => 'filter'])
        ->callAction('create', data: ruleFormData(action: 'star'))
        ->assertHasFormErrors(['actions.0.type']);

    $undo();
});

test('a filter is stored as such and keeps its own actions when edited', function () {
    $undo = Repeater::fake();
    $page = Livewire::test(ListRules::class)->assertSet('activeTab', 'filter');

    $page->callAction('create', data: ruleFormData(action: 'hide'))->assertHasNoFormErrors();
    $filter = Rule::query()->sole();
    expect($filter->kind)->toBe(RuleKind::Filter);

    $page->callAction(TestAction::make('edit')->table($filter), data: ruleFormData(action: 'star'))
        ->assertHasFormErrors(['actions.0.type']);

    // A made-up tab lists both kinds; what a filter may do still depends on the filter.
    Livewire::test(ListRules::class, ['activeTab' => 'made-up'])
        ->callAction(TestAction::make('edit')->table($filter), data: ruleFormData(action: 'star'))
        ->assertHasFormErrors(['actions.0.type']);

    $undo();
    expect($filter->fresh()->actions)->toBe([['type' => 'hide']]);
});

test('testing a rule lists the matching recent articles', function () {
    $feed = Subscription::factory()->for($this->user)->create()->feed;
    deliver($this->user, $feed, ['title' => 'KI im Alltag']);
    deliver($this->user, $feed, ['title' => 'Wetter heute']);
    $rule = Rule::factory()->for($this->user)->matching('title', 'contains', 'KI')->create();

    Livewire::test(ListRules::class, ['activeTab' => 'rule'])
        ->mountAction(TestAction::make('test')->table($rule))
        ->assertMountedActionModalSee('KI im Alltag')
        ->assertMountedActionModalDontSee('Wetter heute');
});

test('settings store duplicate detection and the telegram chat id', function () {
    Livewire::test(Duplicates::class)
        ->fillForm(['enabled' => true, 'by_title' => true, 'window_hours' => 24, 'action' => 'mark_read'])
        ->call('save')
        ->assertHasNoFormErrors();

    Livewire::test(DevicesAndTelegram::class)
        ->fillForm(['telegram_chat_id' => '123456789'])
        ->call('save')
        ->assertHasNoFormErrors();

    $user = $this->user->fresh();
    expect($user->duplicateSettings())->toBe(['enabled' => true, 'by_title' => true, 'window_hours' => 24, 'action' => 'mark_read'])
        ->and($user->telegram_chat_id)->toBe('123456789');
});

test('the feed search can be turned off in the settings', function () {
    expect($this->user->feedSearchEnabled())->toBeTrue();

    Livewire::test(General::class)
        ->assertSchemaStateSet(['feed_search' => true])
        ->fillForm(['feed_search' => false])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->user->fresh()->feedSearchEnabled())->toBeFalse();
});

test('highlight words are stored with the settings and reach the reader', function () {
    Livewire::test(Highlights::class)
        ->fillForm(['highlights' => [['term' => 'Datenschutz', 'color' => '#fbcfe8']]])
        ->call('save')
        ->assertHasNoFormErrors();

    $this->getJson(route('api.v1.bootstrap'))
        ->assertJsonPath('user.settings.highlights.0.term', 'Datenschutz');
});

test('rules can use Claude\'s relevance and topic', function () {
    $undo = Repeater::fake();

    Livewire::test(ListRules::class, ['activeTab' => 'rule'])
        ->callAction('create', data: [
            ...ruleFormData(),
            'conditions' => ['match' => 'all', 'groups' => [
                ['match' => 'any', 'conditions' => [
                    ['field' => 'relevance', 'operator' => 'lte', 'value' => '0'],
                    ['field' => 'topic', 'operator' => 'in', 'topics' => ['Sport', 'Panorama']],
                ]],
            ]],
        ])
        ->assertHasNoFormErrors();

    $undo();
    expect(Rule::query()->sole()->conditions['groups'][0]['conditions'])->toEqual([
        ['field' => 'relevance', 'operator' => 'lte', 'value' => 0],
        ['field' => 'topic', 'operator' => 'in', 'value' => ['Sport', 'Panorama']],
    ]);
});

test('a relevance outside 0 to 3 is rejected', function () {
    $undo = Repeater::fake();

    Livewire::test(ListRules::class, ['activeTab' => 'rule'])
        ->callAction('create', data: [...ruleFormData(), 'conditions' => ['match' => 'all', 'groups' => [
            ['match' => 'all', 'conditions' => [['field' => 'relevance', 'operator' => 'gte', 'value' => '5']]],
        ]]])
        ->assertHasFormErrors(['conditions.groups.0.conditions.0.value']);

    $undo();
});
