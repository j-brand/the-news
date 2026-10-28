<?php

namespace App\Filament\Resources\Subscriptions\Tables;

use App\Enums\FeedHealth;
use App\Filament\Resources\Subscriptions\Schemas\SubscriptionForm;
use App\Jobs\FetchFeedJob;
use App\Models\FeedFetchLog;
use App\Models\Folder;
use App\Models\Subscription;
use App\Models\UserEntry;
use App\Support\Url;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

class SubscriptionsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->with(['feed', 'folder'])
                ->addSelect(['unread_count' => UserEntry::query()
                    ->selectRaw('count(*)')
                    ->whereColumn('user_entries.feed_id', 'subscriptions.feed_id')
                    ->whereColumn('user_entries.user_id', 'subscriptions.user_id')
                    ->where('is_read', false)
                    ->where('is_hidden', false),
                ]))
            ->columns([
                TextColumn::make('title')
                    ->label(__('Title'))
                    ->state(fn (Subscription $record) => $record->displayTitle())
                    ->description(fn (Subscription $record) => $record->feed->url)
                    ->searchable(query: fn (Builder $query, string $search) => $query->where(fn (Builder $q) => $q
                        ->where('title_override', 'ilike', "%{$search}%")
                        ->orWhereHas('feed', fn (Builder $f) => $f
                            ->where('title', 'ilike', "%{$search}%")
                            ->orWhere('url', 'ilike', "%{$search}%")))),
                TextColumn::make('folder.name')
                    ->label(__('Folder'))
                    ->placeholder('–')
                    ->sortable(),
                TextColumn::make('unread_count')
                    ->label(__('Unread'))
                    ->numeric()
                    ->sortable(),
                TextColumn::make('feed.type')
                    ->label(__('Type'))
                    ->badge()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('feed.health')
                    ->label(__('Status'))
                    ->badge()
                    ->tooltip(fn (Subscription $record) => $record->feed->last_error),
                TextColumn::make('feed.last_fetched_at')
                    ->label(__('Last fetched'))
                    ->since()
                    ->placeholder(__('never')),
                TextColumn::make('feed.entries_per_day')
                    ->label(__('Per day'))
                    ->numeric(1)
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('folder_id')
                    ->label(__('Folder'))
                    ->options(fn () => Folder::query()->where('user_id', auth()->id())->orderBy('name')->pluck('name', 'id')),
                SelectFilter::make('health')
                    ->label(__('Status'))
                    ->options(FeedHealth::class)
                    ->query(fn (Builder $query, array $data) => filled($data['value'] ?? null)
                        ? $query->whereHas('feed', fn (Builder $f) => $f->where('health', $data['value']))
                        : $query),
            ])
            ->recordActions([
                EditAction::make()->modalWidth('lg'),
                ActionGroup::make([
                    Action::make('fetchNow')
                        ->label(__('Fetch now'))
                        ->icon(Heroicon::OutlinedArrowPath)
                        ->action(function (Subscription $record): void {
                            $record->feed->forceFill(['disabled_at' => null, 'next_check_at' => now()])->save();
                            FetchFeedJob::dispatch($record->feed_id);

                            Notification::make()->success()->title(__('Fetch has been queued.'))->send();
                        }),
                    Action::make('fetchLog')
                        ->label(__('Fetch log'))
                        ->icon(Heroicon::OutlinedClipboardDocumentList)
                        ->modalHeading(fn (Subscription $record) => __('Fetch log').': '.$record->displayTitle())
                        ->modalSubmitAction(false)
                        ->modalCancelActionLabel(__('Close'))
                        ->modalContent(fn (Subscription $record) => view('filament.fetch-log', [
                            'feed' => $record->feed,
                            'logs' => FeedFetchLog::query()
                                ->where('feed_id', $record->feed_id)
                                ->latest('started_at')
                                ->limit(25)
                                ->get(),
                        ])),
                    Action::make('openSite')
                        ->label(__('Open website'))
                        ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                        ->url(fn (Subscription $record) => Url::isHttp((string) $record->feed->site_url) ? $record->feed->site_url : $record->feed->url, shouldOpenInNewTab: true),
                    DeleteAction::make()
                        ->label(__('Unsubscribe'))
                        ->modalHeading(__('Unsubscribe')),
                ]),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('moveToFolder')
                        ->label(__('Move to folder'))
                        ->icon(Heroicon::OutlinedFolder)
                        ->schema([SubscriptionForm::folderSelect()])
                        ->action(fn (Collection $records, array $data) => Subscription::query()
                            ->whereKey($records->modelKeys())
                            ->where('user_id', auth()->id())
                            ->update(['folder_id' => $data['folder_id'] ?? null]))
                        ->deselectRecordsAfterCompletion(),
                    DeleteBulkAction::make()->label(__('Unsubscribe')),
                ]),
            ]);
    }
}
