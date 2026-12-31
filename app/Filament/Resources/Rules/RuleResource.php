<?php

namespace App\Filament\Resources\Rules;

use App\Enums\NavigationGroup;
use App\Filament\Concerns\ScopesToUser;
use App\Filament\Resources\Rules\Pages\ListRules;
use App\Filament\Resources\Rules\Tables\RulesTable;
use App\Models\Rule;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

/**
 * Filters and rules: the same thing with different actions, so one page with two tabs.
 */
class RuleResource extends Resource
{
    use ScopesToUser;

    protected static ?string $model = Rule::class;

    protected static ?string $slug = 'rules';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFunnel;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Organization;

    protected static ?int $navigationSort = 10;

    public static function getModelLabel(): string
    {
        return __('Rule');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Rules');
    }

    public static function getNavigationLabel(): string
    {
        return __('Filters and rules');
    }

    public static function table(Table $table): Table
    {
        return RulesTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRules::route('/'),
        ];
    }
}
