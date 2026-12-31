<?php

namespace App\Filament\Pages;

use App\Filament\Actions\WriteDigestNowAction;
use App\Models\Subscription;
use App\Models\User;
use App\Notifications\TestNotification;
use App\Services\Ai\AiBudget;
use App\Services\Ai\EntryEnricher;
use App\Services\Ai\LanguageModel;
use App\Support\ExpiryOptions;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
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
 * Personal settings: retention and expiry, highlights, duplicate detection, feed
 * search, Claude, Telegram and Web Push devices.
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
            'expire_hours' => $user->settings['expire_hours'] ?? null,
            'highlights' => $user->settings['highlights'] ?? [],
            'duplicates' => $user->duplicateSettings(),
            'feed_search' => $user->feedSearchEnabled(),
            'telegram_chat_id' => $user->telegram_chat_id,
            'ai' => [...$user->aiSettings(), 'digest_times' => implode(', ', $user->aiSettings()['digest_times'])],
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
                        Select::make('expire_hours')
                            ->label(__('Unread articles expire after'))
                            ->placeholder(__('Never'))
                            ->options(ExpiryOptions::durations())
                            ->in(ExpiryOptions::HOURS)
                            ->helperText(__('Expired articles are marked as read. Can be overridden per folder and feed.')),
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
                $this->interestsSection(),
                $this->aiSection(),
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

    private function interestsSection(): Section
    {
        return Section::make(__('Your interests'))
            ->description(__('Claude rates new articles from 0 (not interesting) to 3 (important) against this text and uses it for the digests. Write freely, a list from most to least important works well. Changes apply to articles arriving from now on.'))
            ->schema([
                Textarea::make('ai.interests')
                    ->hiddenLabel()
                    ->placeholder(__("Most important:\n- local news from Leipzig\n- federal politics\nAlso important:\n- data protection, Linux, science\nNot interested:\n- sports, celebrities, stock prices"))
                    ->rows(12)
                    ->autosize()
                    ->maxLength(2000)
                    ->helperText(fn (): string => $this->feedbackSummary()),
            ])
            ->disabled(fn (): bool => ! app(LanguageModel::class)->available());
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

    private function aiSection(): Section
    {
        $available = app(LanguageModel::class)->available();
        $models = collect((array) config('thenews.ai.models'))
            ->map(fn (array $model): string => __(':model (:input $ / :output $ per million tokens in / out)', [
                'model' => $model['label'],
                'input' => number_format($model['input'], 2, ',', '.'),
                'output' => number_format($model['output'], 2, ',', '.'),
            ]))
            ->all();

        return Section::make(__('AI (Claude)'))
            ->key('ai')
            ->description(fn (): string => $available
                ? __('Recognises articles reporting the same news, rates them against your interests and writes digests, for folders where this is turned on. Titles and teasers of those folders and your interests are sent to Anthropic. Spent this month: :amount $', [
                    'amount' => number_format(app(AiBudget::class)->spentThisMonth($this->user()), 2, ',', '.'),
                ])
                : __('Put a Claude API key into ANTHROPIC_API_KEY to use these features.'))
            ->headerActions([
                // Shown once the briefing of my feed is turned on and saved: the reader shows it only then.
                WriteDigestNowAction::make()
                    ->label(__('Write My feed digest now'))
                    ->visible(fn (): bool => $available && $this->user()->aiSettings()['my_feed_digest']),
            ])
            ->columns(2)
            ->schema([
                Select::make('ai.enrich_model')
                    ->label(__('Model for rating and grouping'))
                    ->options($models)
                    ->selectablePlaceholder(false)
                    ->required(),
                Select::make('ai.digest_model')
                    ->label(__('Model for digests'))
                    ->options($models)
                    ->selectablePlaceholder(false)
                    ->required(),
                TextInput::make('ai.budget_usd')
                    ->label(__('Monthly budget (USD)'))
                    ->helperText(__('No further requests once it is used up.'))
                    ->numeric()
                    ->minValue(0)
                    ->maxValue(1000)
                    ->required(),
                TextInput::make('ai.digest_times')
                    ->label(__('Digest times'))
                    ->helperText(__('Comma-separated, in your time zone.'))
                    ->placeholder('07:00, 18:00')
                    ->regex('/^\s*([01]\d|2[0-3]):[0-5]\d\s*(,\s*([01]\d|2[0-3]):[0-5]\d\s*)*$/')
                    ->maxLength(100),
                Toggle::make('ai.my_feed_digest')
                    ->label(__('Digest for My feed'))
                    ->helperText(__('At the digest times, a summary of the most relevant articles of all folders in My feed, also those without their own digest. The first one comes within a quarter of an hour.'))
                    ->columnSpanFull(),
                Toggle::make('ai.my_feed_digest_push')
                    ->label(__('Push notification when the My feed digest is ready'))
                    ->helperText(__('Goes to the devices listed below under push notifications.'))
                    ->columnSpanFull(),
                Toggle::make('ai.merge_stories')
                    ->label(__('Show the same news only once'))
                    ->helperText(__('Further articles reporting the same news are treated like duplicates (see above).'))
                    ->columnSpanFull(),
                Repeater::make('ai.preferred_feeds')
                    ->label(__('Preferred sources'))
                    ->helperText(__('Which article stays when several report the same news: the topmost source wins, otherwise the first to arrive.'))
                    ->simple(
                        Select::make('feed_id')
                            ->options(fn (): array => $this->user()->subscriptions()->with('feed')->get()
                                ->mapWithKeys(fn (Subscription $subscription): array => [$subscription->feed_id => $subscription->displayTitle()])
                                ->sort()
                                ->all())
                            ->searchable()
                            ->distinct()
                            ->required(),
                    )
                    ->addActionLabel(__('Add source'))
                    ->reorderableWithButtons()
                    ->defaultItems(0)
                    ->maxItems(50)
                    ->columnSpanFull(),
            ])
            ->disabled(! $available);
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
            'expire_hours' => filled($data['expire_hours']) ? (int) $data['expire_hours'] : null,
            'highlights' => array_values(array_map(
                fn (array $item) => ['term' => trim((string) $item['term']), 'color' => (string) $item['color']],
                (array) ($data['highlights'] ?? []),
            )),
            'duplicates' => $data['duplicates'],
            'feed_search' => (bool) $data['feed_search'],
            // Without an API key the section is disabled and not submitted.
            'ai' => isset($data['ai']) ? [
                'interests' => trim((string) ($data['ai']['interests'] ?? '')),
                'enrich_model' => (string) $data['ai']['enrich_model'],
                'digest_model' => (string) $data['ai']['digest_model'],
                'budget_usd' => (float) $data['ai']['budget_usd'],
                'digest_times' => array_values(array_unique(array_filter(array_map(
                    trim(...),
                    explode(',', (string) ($data['ai']['digest_times'] ?? '')),
                )))),
                'merge_stories' => (bool) ($data['ai']['merge_stories'] ?? true),
                'preferred_feeds' => array_values(array_unique(array_map(intval(...), (array) ($data['ai']['preferred_feeds'] ?? [])))),
                'my_feed_digest' => (bool) ($data['ai']['my_feed_digest'] ?? false),
                'my_feed_digest_push' => (bool) ($data['ai']['my_feed_digest_push'] ?? true),
            ] : ($user->settings['ai'] ?? null),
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
