<?php

namespace App\Filament\Resources\Rules\Schemas;

use App\Enums\RuleKind;
use App\Models\Folder;
use App\Models\Subscription;
use App\Services\Rules\ConditionEvaluator;
use App\Services\Rules\RuleEngine;
use Closure;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Validation\Rules\Unique;

/**
 * Form for filters and rules: a two-level condition tree and a list of actions.
 */
class RuleForm
{
    public static function configure(Schema $schema, RuleKind $kind): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->label(__('Name'))
                    ->required()
                    ->maxLength(100)
                    ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule) => $rule->where('user_id', auth()->id())),
                Toggle::make('enabled')
                    ->label(__('Active'))
                    ->default(true),
                Select::make('conditions.match')
                    ->label(__('Combine groups'))
                    ->options(self::matchOptions())
                    ->default('all')
                    ->selectablePlaceholder(false),
                Repeater::make('conditions.groups')
                    ->label(__('Condition groups'))
                    ->addActionLabel(__('Add group'))
                    ->defaultItems(1)
                    ->minItems(1)
                    ->schema([
                        Select::make('match')
                            ->label(__('Combine conditions'))
                            ->options(self::matchOptions())
                            ->default('all')
                            ->selectablePlaceholder(false),
                        Repeater::make('conditions')
                            ->label(__('Conditions'))
                            ->addActionLabel(__('Add condition'))
                            ->defaultItems(1)
                            ->minItems(1)
                            ->columns(3)
                            ->schema(self::conditionFields()),
                    ]),
                Repeater::make('actions')
                    ->label(__('Actions'))
                    ->addActionLabel(__('Add action'))
                    ->defaultItems(1)
                    ->minItems(1)
                    ->columns(2)
                    ->schema([
                        Select::make('type')
                            ->label(__('Action'))
                            ->options(RuleEngine::actionOptions($kind))
                            ->required()
                            ->live(),
                        TextInput::make('tag')
                            ->label(__('Tag'))
                            ->required()
                            ->maxLength(50)
                            ->visible(fn (Get $get) => $get('type') === 'tag'),
                    ]),
                Toggle::make('stop_processing')
                    ->label(__('Stop processing'))
                    ->helperText(__('When this rule matches, later rules are skipped.'))
                    ->visible($kind === RuleKind::Rule),
            ])
            ->columns(1);
    }

    /**
     * Repeater state is keyed by UUIDs; stored rules use plain lists.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function normalize(array $data): array
    {
        $groups = array_values((array) data_get($data, 'conditions.groups', []));

        $data['conditions'] = [
            'match' => data_get($data, 'conditions.match', 'all'),
            'groups' => array_map(fn (array $group) => [
                'match' => $group['match'] ?? 'all',
                'conditions' => array_values(array_map(
                    fn (array $condition) => [
                        'field' => $condition['field'] ?? null,
                        'operator' => $condition['operator'] ?? null,
                        'value' => in_array($condition['field'] ?? null, ConditionEvaluator::ID_FIELDS, true)
                            ? array_map(intval(...), (array) ($condition['ids'] ?? []))
                            : ($condition['value'] ?? null),
                    ],
                    (array) ($group['conditions'] ?? []),
                )),
            ], $groups),
        ];
        $data['actions'] = array_values((array) ($data['actions'] ?? []));

        return $data;
    }

    /**
     * Inverse of normalize(): feed/folder ids live in their own form field.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function prepareForForm(array $data): array
    {
        foreach ((array) data_get($data, 'conditions.groups', []) as $g => $group) {
            foreach ((array) ($group['conditions'] ?? []) as $c => $condition) {
                if (in_array($condition['field'] ?? null, ConditionEvaluator::ID_FIELDS, true)) {
                    $data['conditions']['groups'][$g]['conditions'][$c]['ids'] = (array) ($condition['value'] ?? []);
                    $data['conditions']['groups'][$g]['conditions'][$c]['value'] = null;
                }
            }
        }

        return $data;
    }

    /**
     * @return list<Component|Field>
     */
    private static function conditionFields(): array
    {
        $isIdField = fn (Get $get) => in_array($get('field'), ConditionEvaluator::ID_FIELDS, true);

        return [
            Select::make('field')
                ->label(__('Field'))
                ->options([
                    'title' => __('Title'),
                    'content' => __('Content'),
                    'title_or_content' => __('Title or content'),
                    'author' => __('Author'),
                    'url' => __('URL'),
                    'feed' => __('Feed'),
                    'folder' => __('Folder'),
                ])
                ->required()
                ->live(),
            Select::make('operator')
                ->label(__('Operator'))
                ->options(fn (Get $get) => $isIdField($get)
                    ? ['in' => __('is one of'), 'not_in' => __('is none of')]
                    : [
                        'contains' => __('contains'),
                        'not_contains' => __('does not contain'),
                        'equals' => __('equals'),
                        'starts_with' => __('starts with'),
                        'ends_with' => __('ends with'),
                        'regex' => __('matches regex'),
                        'in' => __('is one of (one per line)'),
                        'not_in' => __('is none of (one per line)'),
                    ])
                ->required()
                ->live(),
            TextInput::make('value')
                ->label(__('Value'))
                ->required()
                ->maxLength(500)
                ->hidden($isIdField)
                ->rules([fn (Get $get) => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                    if ($get('operator') === 'regex' && ! ConditionEvaluator::isValidRegex((string) $value)) {
                        $fail(__('This is not a valid regular expression.'));
                    }
                }]),
            Select::make('ids')
                ->label(fn (Get $get) => $get('field') === 'folder' ? __('Folders') : __('Feeds'))
                ->multiple()
                ->required()
                ->options(fn (Get $get) => $get('field') === 'folder' ? self::folderOptions() : self::feedOptions())
                ->visible($isIdField),
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function matchOptions(): array
    {
        return ['all' => __('All must match'), 'any' => __('Any must match')];
    }

    /**
     * @return array<int, string>
     */
    private static function feedOptions(): array
    {
        return Subscription::query()
            ->where('user_id', auth()->id())
            ->with('feed')
            ->get()
            ->mapWithKeys(fn (Subscription $s) => [$s->feed_id => $s->displayTitle()])
            ->sort()
            ->all();
    }

    /**
     * @return array<int, string>
     */
    private static function folderOptions(): array
    {
        return Folder::query()->where('user_id', auth()->id())->orderBy('name')->pluck('name', 'id')->all();
    }
}
