<?php

namespace App\Filament\Resources\Folders\Tables;

use App\Filament\Actions\WriteDigestNowAction;
use App\Models\Folder;
use App\Services\Ai\LanguageModel;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class FoldersTable
{
    public static function configure(Table $table): Table
    {
        $claudeAvailable = app(LanguageModel::class)->available();

        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->withCount('subscriptions'))
            ->columns([
                TextColumn::make('name')
                    ->label(__('Name'))
                    ->description(fn (Folder $record): string => trans_choice(':count feed|:count feeds', $record->subscriptions_count ?? 0, ['count' => $record->subscriptions_count ?? 0]))
                    ->searchable(),
                ToggleColumn::make('ai_enabled')
                    ->label('Claude')
                    ->visible($claudeAvailable),
                ToggleColumn::make('in_my_feed')
                    ->label(__('My feed'))
                    ->disabled(fn (Folder $record): bool => ! $record->ai_enabled)
                    ->visible($claudeAvailable),
                ToggleColumn::make('digest_enabled')
                    ->label(__('Digest'))
                    ->visible($claudeAvailable),
            ])
            ->description($claudeAvailable
                ? (string) __('Claude: rates and groups the articles of the folder. My feed: shows the important ones there. Digest: the folder gets one of its own. For Claude and digests, titles and teasers are sent to Anthropic.')
                : null)
            ->defaultSort('position')
            ->reorderable('position')
            ->paginated(false)
            ->recordActions([
                ActionGroup::make([
                    EditAction::make(),
                    WriteDigestNowAction::make()
                        ->visible(fn (Folder $record): bool => $record->digest_enabled && $claudeAvailable),
                    DeleteAction::make()
                        ->modalDescription(__('Feeds in this folder are kept and moved out of it.')),
                ]),
            ]);
    }
}
