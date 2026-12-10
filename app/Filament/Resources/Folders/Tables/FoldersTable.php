<?php

namespace App\Filament\Resources\Folders\Tables;

use App\Filament\Actions\WriteDigestNowAction;
use App\Models\Folder;
use App\Services\Ai\LanguageModel;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class FoldersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label(__('Name'))
                    ->searchable(),
                TextColumn::make('subscriptions_count')
                    ->label(__('Feeds'))
                    ->counts('subscriptions'),
            ])
            ->defaultSort('position')
            ->reorderable('position')
            ->paginated(false)
            ->recordActions([
                WriteDigestNowAction::make()
                    ->visible(fn (Folder $record): bool => $record->digest_enabled && app(LanguageModel::class)->available()),
                EditAction::make(),
                DeleteAction::make()
                    ->modalDescription(__('Feeds in this folder are kept and moved out of it.')),
            ]);
    }
}
