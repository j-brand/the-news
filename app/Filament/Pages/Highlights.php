<?php

namespace App\Filament\Pages;

use App\Enums\NavigationGroup;
use App\Models\User;
use BackedEnum;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * Words the reader marks in articles and list titles.
 */
class Highlights extends SettingsPage
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPaintBrush;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Organization;

    protected static ?int $navigationSort = 60;

    protected static function label(): string
    {
        return __('Highlights');
    }

    public function getSubheading(): string
    {
        return __('Words that are marked in articles and list titles.');
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Section::make([
                    Repeater::make('highlights')
                        ->hiddenLabel()
                        ->addActionLabel(__('Add word'))
                        ->columns(2)
                        ->maxItems(50)
                        ->schema([
                            TextInput::make('term')
                                ->label(__('Word or phrase'))
                                ->required()
                                ->minLength(2)
                                ->maxLength(60),
                            Select::make('color')
                                ->label(__('Color'))
                                ->options([
                                    '#fde68a' => __('Yellow'),
                                    '#bbf7d0' => __('Green'),
                                    '#bfdbfe' => __('Blue'),
                                    '#fbcfe8' => __('Pink'),
                                ])
                                ->default('#fde68a')
                                ->selectablePlaceholder(false)
                                ->required(),
                        ]),
                ]),
            ]);
    }

    protected function values(User $user): array
    {
        return ['highlights' => $user->settings['highlights'] ?? []];
    }

    protected function apply(User $user, array $data): void
    {
        self::putSettings($user, ['highlights' => array_values(array_map(
            fn (array $item): array => ['term' => trim((string) $item['term']), 'color' => (string) $item['color']],
            (array) ($data['highlights'] ?? []),
        ))]);
    }
}
