<?php

namespace App\Filament\Pages;

use App\Enums\NavigationGroup;
use App\Filament\Concerns\NeedsClaude;
use App\Models\User;
use App\Services\Ai\EntryEnricher;
use BackedEnum;
use Filament\Forms\Components\Textarea;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * What Claude rates new articles against.
 */
class Interests extends SettingsPage
{
    use NeedsClaude;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSparkles;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Claude;

    protected static ?int $navigationSort = 10;

    protected static function label(): string
    {
        return __('Interests');
    }

    protected function introduction(): string
    {
        return __('Claude rates new articles from 0 (not interesting) to 3 (important) against this text and uses it for the digests. Write freely, a list from most to least important works well. Changes apply to articles arriving from now on.');
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->disabled(! self::claudeAvailable())
            ->components([
                Section::make([
                    Textarea::make('interests')
                        ->label(__('Your interests'))
                        ->hiddenLabel()
                        ->placeholder(__("Most important:\n- local news from Leipzig\n- federal politics\nAlso important:\n- data protection, Linux, science\nNot interested:\n- sports, celebrities, stock prices"))
                        ->rows(12)
                        ->autosize()
                        ->maxLength(2000)
                        ->helperText(fn (): string => $this->feedbackSummary()),
                ]),
            ]);
    }

    protected function values(User $user): array
    {
        return ['interests' => $user->aiSettings()['interests']];
    }

    protected function apply(User $user, array $data): void
    {
        self::putAiSettings($user, ['interests' => trim((string) ($data['interests'] ?? ''))]);
    }

    /**
     * How the verdicts from the reader ("more / less like this") work, with
     * the numbers Claude gets to choose from.
     */
    private function feedbackSummary(): string
    {
        $counts = app(EntryEnricher::class)->verdictCounts($this->user());

        return __('In the reader, "More like this" and "Less like this" show Claude by example what you mean. Your latest :limit verdicts go along with every rating. So far: :more more, :less less.', [
            'limit' => (string) config('thenews.ai.feedback_examples'),
            'more' => (string) $counts['more'],
            'less' => (string) $counts['less'],
        ]);
    }
}
