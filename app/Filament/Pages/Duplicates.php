<?php

namespace App\Filament\Pages;

use App\Enums\NavigationGroup;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Ai\LanguageModel;
use BackedEnum;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * Articles that say the same: recognised by link or title, or by Claude.
 */
class Duplicates extends SettingsPage
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentDuplicate;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Organization;

    protected static ?int $navigationSort = 30;

    protected static function label(): string
    {
        return __('Duplicates');
    }

    public function form(Schema $schema): Schema
    {
        $claudeAvailable = app(LanguageModel::class)->available();

        return $schema
            ->statePath('data')
            ->components([
                Section::make([
                    Select::make('action')
                        ->label(__('What happens to duplicates'))
                        ->options(['hide' => __('Hide'), 'mark_read' => __('Mark as read')])
                        ->selectablePlaceholder(false)
                        ->required(),
                ]),
                Section::make(__('Same article'))
                    ->description(__('Articles that arrive through several feeds are only shown once.'))
                    ->schema([
                        Toggle::make('enabled')
                            ->label(__('Detect duplicates')),
                        Toggle::make('by_title')
                            ->label(__('Also by identical title'))
                            ->helperText(__('In addition to the same link.')),
                        TextInput::make('window_hours')
                            ->label(__('Time window for titles (hours)'))
                            ->numeric()
                            ->minValue(1)
                            ->maxValue(720)
                            ->required(),
                    ]),
                Section::make(__('Same news'))
                    ->description($claudeAvailable
                        ? __('Different articles reporting the same news, recognised by Claude in the folders it rates.')
                        : __('Put a Claude API key into ANTHROPIC_API_KEY to use these features.'))
                    ->schema([
                        Toggle::make('merge_stories')
                            ->label(__('Show the same news only once'))
                            ->helperText(__('Further articles reporting the same news are treated like duplicates.')),
                        Repeater::make('preferred_feeds')
                            ->label(__('Preferred sources'))
                            ->helperText(__('Which article stays when several report the same news: the topmost source wins, otherwise the first to arrive.'))
                            ->simple(
                                Select::make('feed_id')
                                    ->options(fn (): array => $this->user()->subscriptions()->with('feed')->get()
                                        ->mapWithKeys(fn (Subscription $subscription): array => [$subscription->feed_id => $subscription->displayTitle()])
                                        ->sort()
                                        ->all())
                                    ->searchable()
                                    ->distinct()
                                    ->required(),
                            )
                            ->addActionLabel(__('Add source'))
                            ->reorderableWithButtons()
                            ->defaultItems(0)
                            ->maxItems(50),
                    ])
                    ->disabled(! $claudeAvailable),
            ]);
    }

    protected function values(User $user): array
    {
        $ai = $user->aiSettings();

        return [
            ...$user->duplicateSettings(),
            'merge_stories' => $ai['merge_stories'],
            // A feed unsubscribed since is no longer an option and would block saving.
            'preferred_feeds' => array_values(array_intersect(
                $ai['preferred_feeds'],
                $user->subscriptions()->pluck('feed_id')->all(),
            )),
        ];
    }

    protected function apply(User $user, array $data): void
    {
        self::putSettings($user, ['duplicates' => [
            'enabled' => (bool) $data['enabled'],
            'by_title' => (bool) $data['by_title'],
            'window_hours' => (int) $data['window_hours'],
            'action' => (string) $data['action'],
        ]]);

        // Without an API key the section is disabled and not submitted.
        if (array_key_exists('merge_stories', $data)) {
            self::putAiSettings($user, [
                'merge_stories' => (bool) $data['merge_stories'],
                'preferred_feeds' => array_values(array_unique(array_map(intval(...), (array) ($data['preferred_feeds'] ?? [])))),
            ]);
        }
    }
}
