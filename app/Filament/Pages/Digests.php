<?php

namespace App\Filament\Pages;

use App\Enums\NavigationGroup;
use App\Filament\Actions\WriteDigestNowAction;
use App\Filament\Concerns\NeedsClaude;
use App\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * When Claude writes digests, and the one for "my feed".
 */
class Digests extends SettingsPage
{
    use NeedsClaude;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Claude;

    protected static ?int $navigationSort = 20;

    protected static function label(): string
    {
        return __('Digest');
    }

    protected function introduction(): string
    {
        return __('A summary of the most important events. Which folders get one of their own is set at the folder.');
    }

    /**
     * @return list<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            // Shown once the briefing of my feed is turned on and saved: the reader shows it only then.
            WriteDigestNowAction::make()
                ->label(__('Write My feed digest now'))
                ->visible(fn (): bool => self::claudeAvailable() && $this->user()->aiSettings()['my_feed_digest']),
        ];
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->disabled(! self::claudeAvailable())
            ->components([
                Section::make([
                    TextInput::make('digest_times')
                        ->label(__('Digest times'))
                        ->helperText(__('Comma-separated, in your time zone.'))
                        ->placeholder('07:00, 18:00')
                        ->regex('/^\s*([01]\d|2[0-3]):[0-5]\d\s*(,\s*([01]\d|2[0-3]):[0-5]\d\s*)*$/')
                        ->maxLength(100),
                    Toggle::make('my_feed_digest')
                        ->label(__('Digest for My feed'))
                        ->helperText(__('At the digest times, a summary of the most relevant articles of all folders in My feed, also those without their own digest. The first one comes within a quarter of an hour. A push notification can be turned on under "Devices and Telegram".')),
                ]),
            ]);
    }

    protected function values(User $user): array
    {
        $settings = $user->aiSettings();

        return [
            'digest_times' => implode(', ', $settings['digest_times']),
            'my_feed_digest' => $settings['my_feed_digest'],
        ];
    }

    protected function apply(User $user, array $data): void
    {
        self::putAiSettings($user, [
            'digest_times' => array_values(array_unique(array_filter(array_map(
                trim(...),
                explode(',', (string) ($data['digest_times'] ?? '')),
            )))),
            'my_feed_digest' => (bool) $data['my_feed_digest'],
        ]);
    }
}
