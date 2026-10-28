<?php

namespace App\Filament\Resources\FeedHealth\Tables;

use App\Enums\FeedHealth;
use App\Jobs\FetchFeedJob;
use App\Models\Feed;
use App\Models\FeedFetchLog;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class FeedHealthTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->withCount('subscriptions')
                // Problems first.
                ->orderByRaw("CASE health WHEN 'dead' THEN 0 WHEN 'error' THEN 1 WHEN 'warning' THEN 2 ELSE 3 END"))
            ->columns([
                TextColumn::make('title')
                    ->label(__('Feed'))
                    ->formatStateUsing(fn (Feed $record) => $record->displayTitle())
                    ->description(fn (Feed $record) => $record->url)
                    ->searchable(['title', 'url'])
                    ->wrap(),
                TextColumn::make('type')
                    ->label(__('Type'))
                    ->badge()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('health')
                    ->label(__('Status'))
                    ->badge(),
                TextColumn::make('last_error')
                    ->label(__('Last error'))
                    ->limit(60)
                    ->tooltip(fn (Feed $record) => $record->last_error)
                    ->placeholder('–'),
                TextColumn::make('check_interval_min')
                    ->label(__('Interval'))
                    ->formatStateUsing(fn (int $state) => $state >= 60 ? round($state / 60, 1).' h' : $state.' min')
                    ->sortable(),
                TextColumn::make('entries_per_day')
                    ->label(__('Per day'))
                    ->numeric(1)
                    ->sortable(),
                TextColumn::make('last_success_at')
                    ->label(__('Last success'))
                    ->since()
                    ->placeholder('–')
                    ->sortable(),
                TextColumn::make('subscriptions_count')
                    ->label(__('Subscribers')),
            ])
            ->filters([
                SelectFilter::make('health')
                    ->label(__('Status'))
                    ->options(FeedHealth::class),
            ])
            ->recordActions([
                ActionGroup::make([
                    Action::make('fetchNow')
                        ->label(__('Fetch now'))
                        ->icon(Heroicon::OutlinedArrowPath)
                        ->action(function (Feed $record): void {
                            $record->forceFill(['next_check_at' => now()])->save();
                            FetchFeedJob::dispatch($record->id);
                            Notification::make()->success()->title(__('Fetch has been queued.'))->send();
                        }),
                    Action::make('reactivate')
                        ->label(__('Reactivate'))
                        ->icon(Heroicon::OutlinedPlay)
                        ->visible(fn (Feed $record) => $record->disabled_at !== null)
                        ->action(function (Feed $record): void {
                            $record->forceFill([
                                'disabled_at' => null,
                                'consecutive_failures' => 0,
                                'health' => FeedHealth::Ok,
                                'next_check_at' => now(),
                            ])->save();
                            FetchFeedJob::dispatch($record->id);
                            Notification::make()->success()->title(__('Feed reactivated.'))->send();
                        }),
                    Action::make('changeUrl')
                        ->label(__('Change address'))
                        ->icon(Heroicon::OutlinedPencilSquare)
                        ->fillForm(fn (Feed $record) => ['url' => $record->url])
                        ->schema([
                            TextInput::make('url')
                                ->label(__('Feed address'))
                                ->url()
                                ->required()
                                ->maxLength(2000)
                                ->rules([fn (Feed $record) => function (string $attribute, mixed $value, \Closure $fail) use ($record): void {
                                    $taken = Feed::query()
                                        ->where('url_hash', Feed::hashFor((string) $value, $record->source_config))
                                        ->whereKeyNot($record->id)
                                        ->exists();

                                    if ($taken) {
                                        $fail(__('Another feed already uses this address.'));
                                    }
                                }]),
                        ])
                        ->action(function (Feed $record, array $data): void {
                            $record->forceFill([
                                'url' => $data['url'],
                                'etag' => null,
                                'last_modified' => null,
                                'disabled_at' => null,
                                'consecutive_failures' => 0,
                                'next_check_at' => now(),
                            ])->save();
                            FetchFeedJob::dispatch($record->id);
                            Notification::make()->success()->title(__('Address changed, fetch queued.'))->send();
                        }),
                    Action::make('fetchLog')
                        ->label(__('Fetch log'))
                        ->icon(Heroicon::OutlinedClipboardDocumentList)
                        ->modalHeading(fn (Feed $record) => __('Fetch log').': '.$record->displayTitle())
                        ->modalSubmitAction(false)
                        ->modalCancelActionLabel(__('Close'))
                        ->modalContent(fn (Feed $record) => view('filament.fetch-log', [
                            'feed' => $record,
                            'logs' => FeedFetchLog::query()->where('feed_id', $record->id)->latest('started_at')->limit(25)->get(),
                        ])),
                ]),
            ]);
    }
}
