<?php

namespace App\Filament\Resources\SavedSearches;

use App\Enums\NavigationGroup;
use App\Filament\Concerns\ScopesToUser;
use App\Filament\Resources\SavedSearches\Pages\ListSavedSearches;
use App\Filament\Resources\SavedSearches\Schemas\SavedSearchForm;
use App\Filament\Resources\SavedSearches\Tables\SavedSearchesTable;
use App\Models\SavedSearch;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

class SavedSearchResource extends Resource
{
    use ScopesToUser;

    protected static ?string $model = SavedSearch::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMagnifyingGlass;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Organization;

    protected static ?int $navigationSort = 40;

    public static function getModelLabel(): string
    {
        return __('Saved search');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Saved searches');
    }

    public static function form(Schema $schema): Schema
    {
        return SavedSearchForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return SavedSearchesTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSavedSearches::route('/'),
        ];
    }
}
