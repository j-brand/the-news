<?php

namespace App\Filament\Resources\Subscriptions\Pages;

use App\Actions\Feeds\ExportOpml;
use App\Actions\Feeds\ImportOpml;
use App\Actions\Feeds\SubscribeToFeed;
use App\Enums\FeedType;
use App\Filament\Resources\Subscriptions\Schemas\SubscriptionForm;
use App\Filament\Resources\Subscriptions\SubscriptionResource;
use App\Models\Folder;
use App\Models\User;
use App\Services\Feeds\CandidateToken;
use App\Services\Feeds\Discovery\DiscoveredFeed;
use App\Services\Feeds\Discovery\FeedSearch;
use App\Services\Feeds\Discovery\FeedSearchException;
use App\Services\Feeds\Resolvers\SourceResolverChain;
use App\Services\Feeds\ScraperPreview;
use App\Services\Http\HttpFetchException;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ViewField;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Number;
use InvalidArgumentException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ListSubscriptions extends ListRecords
{
    public const string PROBLEMS_TAB = 'problems';

    protected static string $resource = SubscriptionResource::class;

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        /** @var User $user */
        $user = auth()->user();
        $problems = $user->feedsWithProblems()->modelKeys();
        // The collection of saved links has no folder by nature.
        $unfiled = fn (Builder $query): Builder => $query
            ->whereNull('folder_id')
            ->whereRelation('feed', 'type', '!=', FeedType::Saved);

        return [
            'all' => Tab::make(__('All')),
            self::PROBLEMS_TAB => Tab::make(__('Problems'))
                ->badge(count($problems) ?: null)
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereIn('feed_id', $problems)),
            'unfiled' => Tab::make(__('Without folder'))
                ->badge($unfiled($user->subscriptions()->getQuery())->count() ?: null)
                ->badgeColor('gray')
                ->modifyQueryUsing($unfiled),
        ];
    }

    #[Unexposed]
    public function showsProblems(): bool
    {
        return $this->activeTab === self::PROBLEMS_TAB;
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->addFeedAction(),
            $this->addScraperFeedAction(),
            ActionGroup::make([
                $this->importOpmlAction(),
                $this->exportOpmlAction(),
            ])
                ->label('OPML')
                ->icon(Heroicon::OutlinedArrowsUpDown)
                ->button()
                ->color('gray'),
        ];
    }

    private function addFeedAction(): Action
    {
        return Action::make('addFeed')
            ->label(__('Add feed'))
            ->icon(Heroicon::OutlinedPlus)
            ->modalWidth('xl')
            ->steps([
                Step::make(__('Source'))
                    ->schema([
                        TextInput::make('input')
                            ->label(__('Website, feed address or search term'))
                            ->helperText(__('Search by keyword, or enter a website, YouTube channel, Mastodon account (@name@instance) or Bluesky profile.'))
                            ->required()
                            ->maxLength(2000),
                        Hidden::make('candidates'),
                    ])
                    ->afterValidation(function (Get $get, Set $set, SourceResolverChain $resolvers, CandidateToken $tokens): void {
                        /** @var User $user */
                        $user = auth()->user();
                        $input = (string) $get('input');

                        try {
                            $found = $resolvers->resolve($input, $user->feedSearchEnabled());
                        } catch (FeedSearchException $e) {
                            if (! $e->disabled) {
                                report($e);
                            }

                            Notification::make()->danger()->title($e->userMessage())->send();

                            throw new Halt;
                        } catch (HttpFetchException $e) {
                            Notification::make()->danger()
                                ->title(__('The address could not be loaded.'))
                                ->body($e->getMessage())
                                ->send();

                            throw new Halt;
                        }

                        if ($found === []) {
                            Notification::make()->warning()
                                ->title(__('No feed found.'))
                                ->body(FeedSearch::isSearchTerm($input)
                                    ? __('Try other search terms or enter the address of the website.')
                                    : __('Some sites do not link their feed. Try entering the feed address directly.'))
                                ->send();

                            throw new Halt;
                        }

                        // The form state comes back from the browser: only the
                        // signed token decides what gets subscribed, label and
                        // hint are for display.
                        $set('candidates', collect($found)
                            ->mapWithKeys(fn (DiscoveredFeed $feed) => [$feed->key() => [
                                'token' => $tokens->issue($feed, $user),
                                'label' => $feed->title ?? $feed->url,
                                'hint' => self::candidateHint($feed),
                            ]])
                            ->all());
                        $set('feed_key', $found[0]->key());
                    }),
                Step::make(__('Feed'))
                    ->schema([
                        Radio::make('feed_key')
                            ->label(__('Feed'))
                            ->options(fn (Get $get): array => collect((array) $get('candidates'))
                                ->map(fn (mixed $candidate) => (string) data_get($candidate, 'label'))
                                ->all())
                            ->descriptions(fn (Get $get): array => collect((array) $get('candidates'))
                                ->map(fn (mixed $candidate) => (string) data_get($candidate, 'hint'))
                                ->all())
                            ->required(),
                        SubscriptionForm::folderSelect(),
                        TextInput::make('title_override')
                            ->label(__('Custom title'))
                            ->maxLength(250),
                    ]),
            ])
            ->action(function (array $data, SubscribeToFeed $subscribe, CandidateToken $tokens): void {
                /** @var User $user */
                $user = auth()->user();
                $token = data_get($data, ['candidates', (string) ($data['feed_key'] ?? ''), 'token']);
                $candidate = is_string($token) ? $tokens->verify($token, $user) : null;

                if ($candidate === null) {
                    Notification::make()->danger()->title(__('Please search for the feed again.'))->send();

                    throw new Halt;
                }

                $folder = filled($data['folder_id'] ?? null)
                    ? Folder::query()->where('user_id', $user->id)->whereKey((int) $data['folder_id'])->first()
                    : null;

                $subscription = $subscribe->handle(
                    $user,
                    $candidate->url,
                    $folder,
                    $candidate->title,
                    $candidate->type,
                    $candidate->sourceConfig,
                );

                if (filled($data['title_override'] ?? null)) {
                    $subscription->update(['title_override' => $data['title_override']]);
                }

                Notification::make()->success()
                    ->title($subscription->wasRecentlyCreated ? __('Feed added.') : __('You already follow this feed.'))
                    ->send();
            });
    }

    /**
     * Second line of a candidate: feed address, plus description and
     * subscriber count for search results.
     */
    private static function candidateHint(DiscoveredFeed $feed): string
    {
        return collect([
            $feed->description,
            $feed->url,
            $feed->subscribers !== null ? __(':count Feedly followers', ['count' => Number::format($feed->subscribers, locale: 'de')]) : null,
        ])->filter()->implode(' · ');
    }

    /**
     * A feed made from a web page without one, via CSS or XPath selectors.
     */
    private function addScraperFeedAction(): Action
    {
        $selector = fn (string $name, string $label, string $example) => TextInput::make($name)
            ->label($label)
            ->placeholder($example)
            ->maxLength(500);

        return Action::make('addScraperFeed')
            ->label(__('Web page as feed'))
            ->icon(Heroicon::OutlinedGlobeAlt)
            ->color('gray')
            ->slideOver()
            ->schema([
                TextInput::make('url')
                    ->label(__('Page address'))
                    ->url()
                    ->required()
                    ->maxLength(2000),
                Radio::make('selector_type')
                    ->label(__('Selectors'))
                    ->options(['css' => 'CSS', 'xpath' => 'XPath'])
                    ->default('css')
                    ->inline()
                    ->required(),
                $selector('item', __('Item'), 'article.teaser')->required()
                    ->helperText(__('The repeating element; the other selectors are relative to it.')),
                $selector('title', __('Title'), 'h2'),
                $selector('link', __('Link'), 'a.more')
                    ->helperText(__('Empty: the first link of the item.')),
                $selector('content', __('Content'), '.summary'),
                $selector('date', __('Date'), 'time'),
                $selector('image', __('Image'), 'img'),
                Actions::make([
                    Action::make('preview')
                        ->label(__('Load preview'))
                        ->icon(Heroicon::OutlinedEye)
                        ->action(function (Get $get, Set $set, ScraperPreview $preview): void {
                            $set('preview', filled($get('url')) && filled($get('item'))
                                ? $preview->run((string) $get('url'), self::scraperConfig(fn (string $key) => $get($key)))
                                : null);
                        }),
                ]),
                ViewField::make('preview')
                    ->hiddenLabel()
                    ->view('filament.scraper-preview')
                    ->dehydrated(false),
                SubscriptionForm::folderSelect(),
                TextInput::make('title_override')
                    ->label(__('Custom title'))
                    ->maxLength(250),
            ])
            ->action(function (array $data, SubscribeToFeed $subscribe, ScraperPreview $preview): void {
                $config = self::scraperConfig(fn (string $key) => $data[$key] ?? null);
                $check = $preview->run($data['url'], $config, 1);

                if ($check['items'] === []) {
                    Notification::make()->danger()
                        ->title(__('The selectors find no articles.'))
                        ->body($check['error'])
                        ->send();

                    throw new Halt;
                }

                /** @var User $user */
                $user = auth()->user();
                $folder = filled($data['folder_id'] ?? null)
                    ? Folder::query()->where('user_id', $user->id)->whereKey((int) $data['folder_id'])->first()
                    : null;

                $subscription = $subscribe->handle($user, $data['url'], $folder, $check['title'], FeedType::Scraper, $config);

                if (filled($data['title_override'] ?? null)) {
                    $subscription->update(['title_override' => $data['title_override']]);
                }

                Notification::make()->success()
                    ->title($subscription->wasRecentlyCreated ? __('Feed added.') : __('You already follow this feed.'))
                    ->send();
            });
    }

    /**
     * Feed `source_config` from the form fields.
     *
     * @param  callable(string): mixed  $get
     * @return array<string, string>
     */
    private static function scraperConfig(callable $get): array
    {
        $config = ['selector_type' => $get('selector_type') === 'xpath' ? 'xpath' : 'css'];

        foreach (['item', 'title', 'link', 'content', 'date', 'image'] as $key) {
            if (filled($get($key))) {
                $config[$key] = trim((string) $get($key));
            }
        }

        return $config;
    }

    private function importOpmlAction(): Action
    {
        return Action::make('importOpml')
            ->label(__('Import OPML'))
            ->icon(Heroicon::OutlinedArrowUpTray)
            ->schema([
                FileUpload::make('file')
                    ->label(__('OPML file'))
                    ->required()
                    ->storeFiles(false)
                    ->maxSize(5120),
            ])
            ->action(function (array $data, ImportOpml $import): void {
                /** @var TemporaryUploadedFile $file */
                $file = $data['file'];
                /** @var User $user */
                $user = auth()->user();

                try {
                    $stats = $import->handle($user, (string) $file->get());
                } catch (InvalidArgumentException $e) {
                    Notification::make()->danger()->title($e->getMessage())->send();

                    return;
                }

                Notification::make()->success()
                    ->title(__('Import finished.'))
                    ->body(__(':imported feeds imported, :skipped skipped, :folders folders created.', $stats))
                    ->send();
            });
    }

    private function exportOpmlAction(): Action
    {
        return Action::make('exportOpml')
            ->label(__('Export OPML'))
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->action(function (ExportOpml $export): StreamedResponse {
                /** @var User $user */
                $user = auth()->user();
                $xml = $export->handle($user);

                return response()->streamDownload(
                    fn () => print ($xml),
                    'the-news-'.now()->format('Y-m-d').'.opml',
                    ['Content-Type' => 'text/x-opml; charset=UTF-8'],
                );
            });
    }
}
