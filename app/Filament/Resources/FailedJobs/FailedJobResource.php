<?php

namespace App\Filament\Resources\FailedJobs;

use App\Enums\NavigationGroup;
use App\Filament\Concerns\AdminOnly;
use App\Filament\Resources\FailedJobs\Pages\ListFailedJobs;
use App\Models\FailedJob;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Artisan;
use UnitEnum;

/**
 * Failed queue jobs (admins): see why, retry or forget them.
 */
class FailedJobResource extends Resource
{
    use AdminOnly;

    protected static ?string $model = FailedJob::class;

    protected static ?string $slug = 'failed-jobs';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedExclamationTriangle;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::System;

    protected static ?int $navigationSort = 30;

    public static function getModelLabel(): string
    {
        return __('Failed job');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Failed jobs');
    }

    public static function canAccess(): bool
    {
        return self::isAdmin();
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('failed_at', 'desc')
            ->columns([
                TextColumn::make('failed_at')->label(__('Time'))->dateTime('d.m.Y H:i')->sortable(),
                TextColumn::make('queue')->label(__('Queue'))->badge(),
                TextColumn::make('payload')->label(__('Job'))->formatStateUsing(fn (FailedJob $record) => $record->jobName()),
                TextColumn::make('exception')->label(__('Reason'))
                    ->formatStateUsing(fn (FailedJob $record) => $record->reason())
                    ->wrap(),
            ])
            ->recordActions([
                Action::make('retry')
                    ->label(__('Retry'))
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->action(function (FailedJob $record): void {
                        Artisan::call('queue:retry', ['id' => [$record->uuid]]);
                        Notification::make()->success()->title(__('Job queued again.'))->send();
                    }),
                Action::make('forget')
                    ->label(__('Delete'))
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->action(fn (FailedJob $record) => Artisan::call('queue:forget', ['id' => $record->uuid])),
            ])
            ->toolbarActions([
                BulkAction::make('forgetSelected')
                    ->label(__('Delete'))
                    ->color('danger')
                    ->requiresConfirmation()
                    ->action(fn (Collection $records) => $records->each(
                        fn (Model $record) => Artisan::call('queue:forget', ['id' => $record->getAttribute('uuid')]),
                    )),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListFailedJobs::route('/'),
        ];
    }
}
