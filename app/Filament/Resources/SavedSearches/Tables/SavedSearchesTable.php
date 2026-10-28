<?php

namespace App\Filament\Resources\SavedSearches\Tables;

use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class SavedSearchesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label(__('Name'))
                    ->searchable(),
                TextColumn::make('query')
                    ->label(__('Search query'))
                    ->fontFamily('mono'),
                TextColumn::make('entries_count')
                    ->label(__('Matches'))
                    ->counts('entries'),
            ])
            ->defaultSort('position')
            ->reorderable('position')
            ->paginated(false)
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }
}
