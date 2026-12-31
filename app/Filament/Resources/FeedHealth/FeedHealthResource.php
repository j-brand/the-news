<?php

namespace App\Filament\Resources\FeedHealth;

use App\Enums\NavigationGroup;
use App\Filament\Concerns\AdminOnly;
use App\Filament\Resources\FeedHealth\Pages\ListFeedHealth;
use App\Filament\Resources\FeedHealth\Tables\FeedHealthTable;
use App\Models\Feed;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

/**
 * Health of all feeds (global, so admins only): errors, intervals, activity.
 */
class FeedHealthResource extends Resource
{
    use AdminOnly;

    protected static ?string $model = Feed::class;

    protected static ?string $slug = 'feed-health';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHeart;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Sources;

    protected static ?int $navigationSort = 30;

    public static function getModelLabel(): string
    {
        return __('Feed');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Feed health');
    }

    public static function canAccess(): bool
    {
        return self::isAdmin();
    }

    public static function table(Table $table): Table
    {
        return FeedHealthTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListFeedHealth::route('/'),
        ];
    }
}
