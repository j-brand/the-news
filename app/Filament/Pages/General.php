<?php

namespace App\Filament\Pages;

use App\Enums\NavigationGroup;
use App\Models\User;
use App\Support\ExpiryOptions;
use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * Retention and expiry of articles, feed search.
 */
class General extends SettingsPage
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::System;

    protected static ?int $navigationSort = 10;

    protected static function label(): string
    {
        return __('General');
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Section::make(__('Retention'))
                    ->description(__('Starred, read-later and tagged articles are always kept.'))
                    ->schema([
                        TextInput::make('retention_days')
                            ->label(__('Keep articles (days)'))
                            ->numeric()
                            ->minValue(1)
                            ->maxValue(3650)
                            ->placeholder((string) config('thenews.entries.retention_days'))
                            ->helperText(__('Can be overridden per feed. Empty uses the default.')),
                        Select::make('expire_hours')
                            ->label(__('Unread articles expire after'))
                            ->placeholder(__('Never'))
                            ->options(ExpiryOptions::durations())
                            ->in(ExpiryOptions::HOURS)
                            ->helperText(__('Expired articles are marked as read. Can be overridden per folder and feed.')),
                    ]),
                Section::make(__('Feed search'))
                    ->description(__('When adding a feed, search terms (anything that is not an address) are looked up in Feedly\'s feed directory.'))
                    ->schema([
                        Toggle::make('feed_search')
                            ->label(__('Search for feeds by keyword'))
                            ->helperText(__('Search terms are sent to Feedly (cloud.feedly.com). Addresses are always resolved by this server alone.')),
                    ]),
            ]);
    }

    protected function values(User $user): array
    {
        return [
            'retention_days' => $user->settings['retention_days'] ?? null,
            'expire_hours' => $user->settings['expire_hours'] ?? null,
            'feed_search' => $user->feedSearchEnabled(),
        ];
    }

    protected function apply(User $user, array $data): void
    {
        self::putSettings($user, [
            'retention_days' => filled($data['retention_days']) ? (int) $data['retention_days'] : null,
            'expire_hours' => filled($data['expire_hours']) ? (int) $data['expire_hours'] : null,
            'feed_search' => (bool) $data['feed_search'],
        ]);
    }
}
