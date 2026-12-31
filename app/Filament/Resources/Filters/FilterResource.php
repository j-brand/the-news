<?php

namespace App\Filament\Resources\Filters;

use App\Enums\NavigationGroup;
use App\Enums\RuleKind;
use App\Filament\Concerns\ScopesToUser;
use App\Filament\Resources\Filters\Pages\ListFilters;
use App\Filament\Resources\Rules\Schemas\RuleForm;
use App\Filament\Resources\Rules\Tables\RulesTable;
use App\Models\Rule;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class FilterResource extends Resource
{
    use ScopesToUser {
        getEloquentQuery as protected userQuery;
    }

    public const RuleKind KIND = RuleKind::Filter;

    protected static ?string $model = Rule::class;

    protected static ?string $slug = 'filters';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFunnel;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Organization;

    protected static ?int $navigationSort = 10;

    public static function getModelLabel(): string
    {
        return __('Filter');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Filters');
    }

    /**
     * @return Builder<Rule>
     */
    public static function getEloquentQuery(): Builder
    {
        /** @var Builder<Rule> $query */
        $query = static::userQuery();

        return $query->where('kind', self::KIND->value);
    }

    public static function form(Schema $schema): Schema
    {
        return RuleForm::configure($schema, self::KIND);
    }

    public static function table(Table $table): Table
    {
        return RulesTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListFilters::route('/'),
        ];
    }
}
