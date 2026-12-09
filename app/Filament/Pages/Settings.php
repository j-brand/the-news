<?php

namespace App\Filament\Pages;

use App\Models\User;
use App\Notifications\TestNotification;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Form;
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

/**
 * Personal settings: retention, highlights, duplicate detection, feed
 * search, Telegram and Web Push devices.
 *
 * @property-read Schema $form
 */
class Settings extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static ?int $navigationSort = 90;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function getNavigationLabel(): string
    {
        return __('Settings');
    }

    public function getTitle(): string
    {
        return __('Settings');
    }

    public function mount(): void
    {
        $user = $this->user();

        $this->form->fill([
            'retention_days' => $user->settings['retention_days'] ?? null,
            'highlights' => $user->settings['highlights'] ?? [],
            'duplicates' => $user->duplicateSettings(),
            'feed_search' => $user->feedSearchEnabled(),
            'telegram_chat_id' => $user->telegram_chat_id,
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Section::make(__('Retention'))
                    ->description(__('Starred, read-later and tagged articles are always kept.'))
                    ->schema([
                        TextInput::make('retention_days')
                            ->label(__('Keep articles (days)'))
                            ->numeric()
                            ->minValue(1)
                            ->maxValue(3650)
                            ->placeholder((string) config('thenews.entries.retention_days'))
                            ->helperText(__('Can be overridden per feed. Empty uses the default.')),
                    ]),
                Section::make(__('Highlights'))
                    ->description(__('Words that are marked in articles and list titles.'))
                    ->schema([
                        Repeater::make('highlights')
                            ->hiddenLabel()
                            ->addActionLabel(__('Add word'))
                            ->columns(2)
                            ->maxItems(50)
                            ->schema([
                                TextInput::make('term')
                                    ->label(__('Word or phrase'))
                                    ->required()
                                    ->minLength(2)
                                    ->maxLength(60),
                                Select::make('color')
                                    ->label(__('Color'))
                                    ->options([
                                        '#fde68a' => __('Yellow'),
                                        '#bbf7d0' => __('Green'),
                                        '#bfdbfe' => __('Blue'),
                                        '#fbcfe8' => __('Pink'),
                                    ])
                                    ->default('#fde68a')
                                    ->selectablePlaceholder(false)
                                    ->required(),
                            ]),
                    ]),
                Section::make(__('Duplicates'))
                    ->description(__('Articles that arrive through several feeds are only shown once.'))
                    ->columns(2)
                    ->schema([
                        Toggle::make('duplicates.enabled')
                            ->label(__('Detect duplicates'))
                            ->columnSpanFull(),
                        Toggle::make('duplicates.by_title')
                            ->label(__('Also by identical title'))
                            ->helperText(__('In addition to the same link.'))
                            ->columnSpanFull(),
                        TextInput::make('duplicates.window_hours')
                            ->label(__('Time window for titles (hours)'))
                            ->numeric()
                            ->minValue(1)
                            ->maxValue(720)
                            ->required(),
                        Select::make('duplicates.action')
                            ->label(__('What happens to duplicates'))
                            ->options(['hide' => __('Hide'), 'mark_read' => __('Mark as read')])
                            ->selectablePlaceholder(false)
                            ->required(),
                    ]),
                Section::make(__('Feed search'))
                    ->description(__('When adding a feed, search terms (anything that is not an address) are looked up in Feedly\'s feed directory.'))
                    ->schema([
                        Toggle::make('feed_search')
                            ->label(__('Search for feeds by keyword'))
                            ->helperText(__('Search terms are sent to Feedly (cloud.feedly.com). Addresses are always resolved by this server alone.')),
                    ]),
                Section::make(__('Telegram'))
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

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([
                    Actions::make([
                        Action::make('save')->label(__('Save'))->submit('save'),
                    ]),
                ]),
            Section::make(__('Push notifications'))
                ->description(__('Devices are added in the reader (menu → notifications on this device).'))
                ->schema([EmbeddedTable::make()]),
        ]);
    }

    public function save(): void
    {
        $data = $this->form->getState();
        $user = $this->user();

        $user->settings = [
            ...($user->settings ?? []),
            'retention_days' => filled($data['retention_days']) ? (int) $data['retention_days'] : null,
            'highlights' => array_values(array_map(
                fn (array $item) => ['term' => trim((string) $item['term']), 'color' => (string) $item['color']],
                (array) ($data['highlights'] ?? []),
            )),
            'duplicates' => $data['duplicates'],
            'feed_search' => (bool) $data['feed_search'],
        ];
        $user->telegram_chat_id = filled($data['telegram_chat_id']) ? (string) $data['telegram_chat_id'] : null;
        $user->save();

        Notification::make()->success()->title(__('Saved.'))->send();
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

    private function user(): User
    {
        /** @var User $user */
        $user = auth()->user();

        return $user;
    }
}
