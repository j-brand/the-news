<?php

namespace App\Filament\Resources\FeedHealth;

use App\Filament\Resources\FeedHealth\Pages\ListFeedHealth;
use App\Filament\Resources\FeedHealth\Tables\FeedHealthTable;
use App\Models\Feed;
use App\Models\User;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

/**
 * Health of all feeds (global, so admins only): errors, intervals, activity.
 */
class FeedHealthResource extends Resource
{
    protected static ?string $model = Feed::class;

    protected static ?string $slug = 'feed-health';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHeart;

    protected static ?int $navigationSort = 80;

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
        $user = auth()->user();

        return $user instanceof User && $user->is_admin;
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
