<?php

namespace App\Filament\Resources\SavedSearches\Schemas;

use App\Models\Folder;
use App\Models\Subscription;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;
use Illuminate\Validation\Rules\Unique;

class SavedSearchForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->label(__('Name'))
                    ->required()
                    ->maxLength(100)
                    ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule) => $rule->where('user_id', auth()->id())),
                TextInput::make('query')
                    ->label(__('Search query'))
                    ->required()
                    ->minLength(2)
                    ->maxLength(200)
                    ->helperText(__('Words are combined with AND. "Exact phrase", word OR word, -excluded.')),
                Select::make('feed_id')
                    ->label(__('Only in feed'))
                    ->placeholder(__('All feeds'))
                    ->options(fn () => Subscription::query()
                        ->where('user_id', auth()->id())
                        ->with('feed')
                        ->get()
                        ->mapWithKeys(fn (Subscription $s) => [$s->feed_id => $s->displayTitle()])
                        ->sort()
                        ->all())
                    ->searchable(),
                Select::make('folder_id')
                    ->label(__('Only in folder'))
                    ->placeholder(__('All folders'))
                    ->options(fn () => Folder::query()->where('user_id', auth()->id())->orderBy('name')->pluck('name', 'id')->all()),
                Select::make('max_age_days')
                    ->label(__('Time window'))
                    ->placeholder(__('Any time'))
                    ->options([7 => __('Last 7 days'), 30 => __('Last 30 days'), 90 => __('Last 90 days')]),
            ])
            ->columns(1);
    }
}
