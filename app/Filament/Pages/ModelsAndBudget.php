<?php

namespace App\Filament\Pages;

use App\Enums\NavigationGroup;
use App\Filament\Concerns\NeedsClaude;
use App\Models\User;
use App\Services\Ai\AiBudget;
use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * Which Claude models do the work, what they may cost and what they did cost.
 */
class ModelsAndBudget extends SettingsPage
{
    use NeedsClaude;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCurrencyDollar;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Claude;

    protected static ?int $navigationSort = 30;

    protected static function label(): string
    {
        return __('Models and budget');
    }

    protected function introduction(): string
    {
        return __('Claude recognises articles reporting the same news, rates them against your interests and writes digests, for folders where this is turned on. Titles and teasers of those folders and your interests are sent to Anthropic.');
    }

    public function form(Schema $schema): Schema
    {
        $models = collect((array) config('thenews.ai.models'))
            ->map(fn (array $model): string => __(':model (:input $ / :output $ per million tokens in / out)', [
                'model' => $model['label'],
                'input' => self::amount($model['input']),
                'output' => self::amount($model['output']),
            ]))
            ->all();

        return $schema
            ->statePath('data')
            ->disabled(! self::claudeAvailable())
            ->components([
                Section::make(__('Spent this month'))
                    ->schema([
                        Text::make(fn (): string => $this->usage('enrich', __('Rating and grouping'))),
                        Text::make(fn (): string => $this->usage('digest', __('Digests'))),
                        Text::make(fn (): string => __('Together: :amount $ of :budget $', [
                            'amount' => self::amount(app(AiBudget::class)->spentThisMonth($this->user())),
                            'budget' => self::amount($this->user()->aiSettings()['budget_usd']),
                        ])),
                    ]),
                Section::make([
                    Select::make('enrich_model')
                        ->label(__('Model for rating and grouping'))
                        ->options($models)
                        ->selectablePlaceholder(false)
                        ->required(),
                    Select::make('digest_model')
                        ->label(__('Model for digests'))
                        ->options($models)
                        ->selectablePlaceholder(false)
                        ->required(),
                    TextInput::make('budget_usd')
                        ->label(__('Monthly budget (USD)'))
                        ->helperText(__('No further requests once it is used up.'))
                        ->numeric()
                        ->minValue(0)
                        ->maxValue(1000)
                        ->required(),
                ]),
            ]);
    }

    protected function values(User $user): array
    {
        $settings = $user->aiSettings();

        return [
            'enrich_model' => $settings['enrich_model'],
            'digest_model' => $settings['digest_model'],
            'budget_usd' => $settings['budget_usd'],
        ];
    }

    protected function apply(User $user, array $data): void
    {
        self::putAiSettings($user, [
            'enrich_model' => (string) $data['enrich_model'],
            'digest_model' => (string) $data['digest_model'],
            'budget_usd' => (float) $data['budget_usd'],
        ]);
    }

    private function usage(string $kind, string $label): string
    {
        $usage = app(AiBudget::class)->usageThisMonth($this->user(), $kind);

        return $label.': '.trans_choice(':amount $ in :count request|:amount $ in :count requests', $usage['requests'], [
            'amount' => self::amount($usage['cost']),
        ]);
    }

    private static function amount(float $usd): string
    {
        return number_format($usd, 2, ',', '.');
    }
}
