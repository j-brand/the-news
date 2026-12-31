<?php

namespace App\Filament\Resources\Rules\Tables;

use App\Enums\RuleKind;
use App\Filament\Resources\Rules\Pages\ListRules;
use App\Filament\Resources\Rules\Schemas\RuleForm;
use App\Models\Rule;
use App\Services\Rules\RuleTester;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;

/**
 * Table for filters and rules, with "test" and "apply to existing entries".
 */
class RulesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label(__('Name'))
                    ->searchable(),
                ToggleColumn::make('enabled')
                    ->label(__('Active')),
                TextColumn::make('match_count')
                    ->label(__('Matches'))
                    ->numeric(),
                TextColumn::make('last_matched_at')
                    ->label(__('Last match'))
                    ->since()
                    ->placeholder('–'),
            ])
            ->defaultSort('position')
            ->reorderable('position')
            ->paginated(false)
            ->emptyStateHeading(fn (ListRules $livewire): string => $livewire->kind() === RuleKind::Filter ? __('No filters yet') : __('No rules yet'))
            ->recordActions([
                Action::make('test')
                    ->label(__('Test'))
                    ->icon(Heroicon::OutlinedBeaker)
                    ->modalHeading(fn (Rule $record) => __('Test').': '.$record->name)
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel(__('Close'))
                    ->modalContent(fn (Rule $record) => view('filament.rule-test', [
                        'matches' => app(RuleTester::class)->matches($record->user_id, $record->conditions),
                        'limit' => (int) config('rules.test_limit'),
                    ])),
                ActionGroup::make([
                    EditAction::make()
                        ->slideOver()
                        ->schema(fn (Schema $schema, Rule $record): Schema => RuleForm::configure($schema->columns(2), $record->kind))
                        ->mutateRecordDataUsing(fn (array $data) => RuleForm::prepareForForm($data))
                        ->mutateDataUsing(fn (array $data) => RuleForm::normalize($data)),
                    Action::make('applyToExisting')
                        ->label(__('Apply to existing articles'))
                        ->icon(Heroicon::OutlinedArrowPath)
                        ->requiresConfirmation()
                        ->modalDescription(fn () => __('Runs the actions on matching articles among the last :count. No notifications are sent.', ['count' => (int) config('rules.test_limit')]))
                        ->action(function (Rule $record): void {
                            $changed = app(RuleTester::class)->applyToExisting($record);

                            Notification::make()
                                ->success()
                                ->title(trans_choice(':count article changed.|:count articles changed.', $changed, ['count' => $changed]))
                                ->send();
                        }),
                    DeleteAction::make(),
                ]),
            ]);
    }
}
