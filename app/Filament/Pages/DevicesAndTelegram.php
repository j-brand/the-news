<?php

namespace App\Filament\Pages;

use App\Enums\NavigationGroup;
use App\Models\User;
use App\Notifications\TestNotification;
use App\Services\Ai\LanguageModel;
use App\Services\Cinema\CinemaSettings;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Notification as Notifier;
use NotificationChannels\WebPush\PushSubscription;
use Throwable;
use UnitEnum;

/**
 * Where notifications go: Web Push devices and the Telegram chat.
 */
class DevicesAndTelegram extends SettingsPage implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBell;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Notifications;

    protected static ?int $navigationSort = 10;

    protected static function label(): string
    {
        return __('Devices and Telegram');
    }

    public function getSubheading(): string
    {
        return __('Which articles are announced is set by your rules.');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Push notifications'))
                ->description(__('Devices are added in the reader (menu → notifications on this device).'))
                ->schema([EmbeddedTable::make()]),
            $this->formComponent(),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Section::make(__('Digest'))
                    ->schema([
                        Toggle::make('my_feed_digest_push')
                            ->label(__('Push notification when the My feed digest is ready'))
                            ->helperText(__('Goes to the devices listed above.')),
                    ])
                    ->visible(app(LanguageModel::class)->available()),
                Section::make(__('Cinema'))
                    ->description(__('Goes to the devices listed above.'))
                    ->schema([
                        Toggle::make('cinema_watched_push')
                            ->label(__('Push notifications for films on my list'))
                            ->helperText(__('When the cinema announces showtimes, and on the day of the release.')),
                        Toggle::make('cinema_weekly_push')
                            ->label(__('Weekly push notification with new films'))
                            ->helperText(__('Wednesdays at 18:00: what starts in the following week.')),
                    ])
                    ->visible(app(CinemaSettings::class)->enabled()),
                Section::make(__('Telegram'))
                    ->key('telegram')
                    ->description(__('Create a bot with @BotFather, put its token into TELEGRAM_BOT_TOKEN, send it a message and enter your chat id here.'))
                    ->schema([
                        TextInput::make('telegram_chat_id')
                            ->label(__('Chat ID'))
                            ->maxLength(64)
                            ->regex('/^-?\d+$/'),
                    ])
                    ->headerActions([
                        Action::make('testTelegram')
                            ->label(__('Send test'))
                            ->icon(Heroicon::OutlinedPaperAirplane)
                            ->action(fn () => $this->sendTelegramTest()),
                    ]),
            ]);
    }

    protected function values(User $user): array
    {
        return [
            'my_feed_digest_push' => $user->aiSettings()['my_feed_digest_push'],
            'cinema_watched_push' => $user->cinemaSettings()['watched_push'],
            'cinema_weekly_push' => $user->cinemaSettings()['weekly_push'],
            'telegram_chat_id' => $user->telegram_chat_id,
        ];
    }

    protected function apply(User $user, array $data): void
    {
        $user->telegram_chat_id = filled($data['telegram_chat_id']) ? (string) $data['telegram_chat_id'] : null;

        // Without an API key the section is hidden and not submitted.
        if (array_key_exists('my_feed_digest_push', $data)) {
            self::putAiSettings($user, ['my_feed_digest_push' => (bool) $data['my_feed_digest_push']]);
        }

        if (array_key_exists('cinema_watched_push', $data)) {
            self::putSettings($user, ['cinema' => [
                ...$user->cinemaSettings(),
                'watched_push' => (bool) $data['cinema_watched_push'],
                'weekly_push' => (bool) $data['cinema_weekly_push'],
            ]]);
        }
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => $this->user()->pushSubscriptions()->getQuery())
            ->columns([
                TextColumn::make('device_label')
                    ->label(__('Device'))
                    ->placeholder(__('Unknown device')),
                TextColumn::make('endpoint')
                    ->label(__('Push service'))
                    ->formatStateUsing(fn (string $state) => parse_url($state, PHP_URL_HOST)),
                TextColumn::make('created_at')
                    ->label(__('Added'))
                    ->since(),
            ])
            ->headerActions([
                Action::make('testPush')
                    ->label(__('Send test'))
                    ->icon(Heroicon::OutlinedBellAlert)
                    ->action(fn () => $this->sendTest('webpush')),
            ])
            ->recordActions([
                DeleteAction::make()->modalHeading(fn (PushSubscription $record) => __('Remove device')),
            ])
            ->paginated(false)
            ->emptyStateHeading(__('No devices yet'));
    }

    private function sendTelegramTest(): void
    {
        $chatId = $this->data['telegram_chat_id'] ?? null;

        if (blank(config('services.telegram-bot-api.token')) || blank($chatId)) {
            Notification::make()->warning()->title(__('Bot token or chat id missing.'))->send();

            return;
        }

        $this->deliver(fn () => Notifier::route('telegram', (string) $chatId)->notifyNow(new TestNotification('telegram')));
    }

    private function sendTest(string $channel): void
    {
        if (! $this->user()->canReceive($channel)) {
            Notification::make()->warning()->title(__('No device registered yet.'))->send();

            return;
        }

        $this->deliver(fn () => $this->user()->notifyNow(new TestNotification('webpush')));
    }

    private function deliver(callable $send): void
    {
        try {
            $send();
            Notification::make()->success()->title(__('Test sent.'))->send();
        } catch (Throwable $e) {
            // Channel errors can contain the bot token (it is part of the API URL).
            report($e);
            Notification::make()->danger()->title(__('Sending failed.'))->body(__('Check the settings; details are in the log.'))->send();
        }
    }
}
