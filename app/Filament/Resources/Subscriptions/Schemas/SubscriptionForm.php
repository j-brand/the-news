<?php

namespace App\Filament\Resources\Subscriptions\Schemas;

use App\Models\Folder;
use App\Models\Subscription;
use App\Support\ExpiryOptions;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;

class SubscriptionForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('title_override')
                    ->label(__('Custom title'))
                    ->placeholder(fn (?Subscription $record) => $record?->feed->title)
                    ->maxLength(250),
                self::folderSelect(),
                Toggle::make('fetch_full_text')
                    ->label(__('Always load full text'))
                    ->helperText(__('For feeds that only contain teasers.')),
                TextInput::make('retention_days')
                    ->label(__('Keep articles (days)'))
                    ->numeric()
                    ->minValue(1)
                    ->maxValue(3650)
                    ->placeholder((string) config('thenews.entries.retention_days'))
                    ->helperText(__('Empty uses the default. Starred and read-later articles are always kept.')),
                self::expirySelect(__('Empty uses the folder or your default.')),
                Select::make('view_mode')
                    ->label(__('View'))
                    ->placeholder(__('Default'))
                    ->options([
                        'list' => __('Compact list'),
                        'magazine' => __('Magazine'),
                        'cards' => __('Cards'),
                    ]),
            ])
            ->columns(1);
    }

    /**
     * Unread articles are marked as read after this many hours; shared with the folder form.
     */
    public static function expirySelect(string $inheritHint): Select
    {
        return Select::make('expire_hours')
            ->label(__('Unread articles expire after'))
            ->placeholder(__('Default'))
            ->options(ExpiryOptions::withNever())
            ->in(ExpiryOptions::allowed())
            ->helperText(__('Expired articles are marked as read. Starred and read-later articles never expire.').' '.$inheritHint);
    }

    public static function folderSelect(): Select
    {
        return Select::make('folder_id')
            ->label(__('Folder'))
            ->placeholder(__('No folder'))
            ->options(fn () => Folder::query()
                ->where('user_id', auth()->id())
                ->orderBy('position')
                ->orderBy('name')
                ->pluck('name', 'id'))
            ->in(fn () => Folder::query()->where('user_id', auth()->id())->pluck('id'))
            ->createOptionForm([
                TextInput::make('name')->label(__('Name'))->required()->maxLength(100),
            ])
            ->createOptionUsing(fn (array $data): int => Folder::query()->firstOrCreate(
                ['user_id' => auth()->id(), 'name' => $data['name']],
                ['position' => (int) Folder::query()->where('user_id', auth()->id())->max('position') + 1],
            )->id);
    }
}
