<?php

namespace App\Filament\Resources\Rules;

use App\Enums\NavigationGroup;
use App\Enums\RuleKind;
use App\Filament\Concerns\ScopesToUser;
use App\Filament\Resources\Rules\Pages\ListRules;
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

class RuleResource extends Resource
{
    use ScopesToUser {
        getEloquentQuery as protected userQuery;
    }

    public const RuleKind KIND = RuleKind::Rule;

    protected static ?string $model = Rule::class;

    protected static ?string $slug = 'rules';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBolt;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Organization;

    protected static ?int $navigationSort = 20;

    public static function getModelLabel(): string
    {
        return __('Rule');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Rules');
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
            'index' => ListRules::route('/'),
        ];
    }
}
