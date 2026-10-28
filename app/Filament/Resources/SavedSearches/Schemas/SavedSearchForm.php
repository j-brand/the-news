<?php

namespace App\Filament\Resources\SavedSearches\Schemas;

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
            ])
            ->columns(1);
    }
}
