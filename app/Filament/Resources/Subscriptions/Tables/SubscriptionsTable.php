<?php

namespace App\Filament\Resources\Subscriptions\Tables;

use App\Enums\FeedDelivery;
use App\Enums\FeedHealth;
use App\Enums\FeedType;
use App\Filament\Concerns\AdminOnly;
use App\Filament\Resources\Subscriptions\Pages\ListSubscriptions;
use App\Filament\Resources\Subscriptions\Schemas\SubscriptionForm;
use App\Jobs\FetchFeedJob;
use App\Models\Feed;
use App\Models\FeedFetchLog;
use App\Models\Folder;
use App\Models\Subscription;
use App\Models\UserEntry;
use App\Support\Url;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\Relation;

class SubscriptionsTable
{
    use AdminOnly;

    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->with(['folder', 'feed' => fn (Relation $feeds) => $feeds->withMax('entries', 'published_at')])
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
                    // Under the title, because on a phone further columns are out of view.
                    ->description(fn (Subscription $record, ListSubscriptions $livewire): string => $livewire->showsProblems()
                        ? self::problem($record->feed)
                        : $record->feed->url)
                    ->wrap(fn (ListSubscriptions $livewire): bool => $livewire->showsProblems())
                    ->searchable(query: fn (Builder $query, string $search) => $query->where(fn (Builder $q) => $q
                        ->where('title_override', 'ilike', "%{$search}%")
                        ->orWhereHas('feed', fn (Builder $f) => $f
                            ->where('title', 'ilike', "%{$search}%")
                            ->orWhere('url', 'ilike', "%{$search}%")))),
                TextColumn::make('folder.name')
                    ->label(__('Folder'))
                    ->placeholder('–')
                    ->sortable()
                    ->hidden(fn (ListSubscriptions $livewire): bool => $livewire->showsProblems()),
                TextColumn::make('unread_count')
                    ->label(__('Unread'))
                    ->numeric()
                    ->sortable()
                    ->hidden(fn (ListSubscriptions $livewire): bool => $livewire->showsProblems()),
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
                    ->placeholder(__('never'))
                    ->hidden(fn (ListSubscriptions $livewire): bool => $livewire->showsProblems()),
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
                    self::changeUrlAction(),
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

    /**
     * Why the feed is listed under "problems", in the words of the reader,
     * plus the last technical error.
     */
    private static function problem(Feed $feed): string
    {
        $date = $feed->deliverySince()?->timezone(auth()->user()->timezone ?? config('app.timezone'))->format('d.m.Y');

        $reason = match ($feed->delivery()) {
            FeedDelivery::Ok => null,
            FeedDelivery::Failing => (string) ($date !== null
                ? __('This feed has not been reachable since :date.', ['date' => $date])
                : __('This feed has never been reachable.')),
            FeedDelivery::Silent => (string) ($date !== null
                ? __('This feed has brought nothing new since :date.', ['date' => $date])
                : __('This feed has no recent articles.')),
        };

        return trim($reason.' '.$feed->last_error);
    }

    /**
     * For admins only: the feed and its address are shared by all subscribers.
     */
    private static function changeUrlAction(): Action
    {
        return Action::make('changeUrl')
            ->label(__('Change address'))
            ->icon(Heroicon::OutlinedPencilSquare)
            ->visible(fn (Subscription $record): bool => self::isAdmin() && $record->feed->type !== FeedType::Saved)
            ->fillForm(fn (Subscription $record): array => ['url' => $record->feed->url])
            ->schema([
                TextInput::make('url')
                    ->label(__('Feed address'))
                    ->url()
                    ->required()
                    ->maxLength(2000)
                    ->rules([fn (Subscription $record) => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                        $taken = Feed::query()
                            ->where('url_hash', Feed::hashFor((string) $value, $record->feed->source_config))
                            ->whereKeyNot($record->feed_id)
                            ->exists();

                        if ($taken) {
                            $fail(__('Another feed already uses this address.'));
                        }
                    }]),
            ])
            ->action(function (Subscription $record, array $data): void {
                $record->feed->forceFill([
                    'url' => $data['url'],
                    'etag' => null,
                    'last_modified' => null,
                    'disabled_at' => null,
                    'consecutive_failures' => 0,
                    'next_check_at' => now(),
                ])->save();
                FetchFeedJob::dispatch($record->feed_id);

                Notification::make()->success()->title(__('Address changed, fetch queued.'))->send();
            });
    }
}
