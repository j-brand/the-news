<?php

namespace App\Filament\Resources\Subscriptions\Pages;

use App\Actions\Feeds\ExportOpml;
use App\Actions\Feeds\ImportOpml;
use App\Actions\Feeds\SubscribeToFeed;
use App\Filament\Resources\Subscriptions\Schemas\SubscriptionForm;
use App\Filament\Resources\Subscriptions\SubscriptionResource;
use App\Models\Folder;
use App\Models\User;
use App\Services\Feeds\Discovery\DiscoveredFeed;
use App\Services\Feeds\Discovery\FeedDiscoverer;
use App\Services\Http\HttpFetchException;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use InvalidArgumentException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ListSubscriptions extends ListRecords
{
    protected static string $resource = SubscriptionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            $this->addFeedAction(),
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
                            ->label(__('Website or feed address'))
                            ->placeholder('https://…')
                            ->required()
                            ->maxLength(2000),
                        Hidden::make('candidates'),
                    ])
                    ->afterValidation(function (Get $get, Set $set, FeedDiscoverer $discoverer): void {
                        try {
                            $found = $discoverer->discover((string) $get('input'));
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
                                ->body(__('Some sites do not link their feed. Try entering the feed address directly.'))
                                ->send();

                            throw new Halt;
                        }

                        $set('candidates', collect($found)
                            ->mapWithKeys(fn (DiscoveredFeed $feed) => [$feed->url => $feed->title ?? $feed->url])
                            ->all());
                        $set('feed_url', $found[0]->url);
                    }),
                Step::make(__('Feed'))
                    ->schema([
                        Radio::make('feed_url')
                            ->label(__('Feed'))
                            ->options(fn (Get $get): array => (array) $get('candidates'))
                            ->descriptions(fn (Get $get): array => collect((array) $get('candidates'))
                                ->mapWithKeys(fn ($title, $url) => [$url => $url])
                                ->all())
                            ->required(),
                        SubscriptionForm::folderSelect(),
                        TextInput::make('title_override')
                            ->label(__('Custom title'))
                            ->maxLength(250),
                    ]),
            ])
            ->action(function (array $data, SubscribeToFeed $subscribe): void {
                /** @var User $user */
                $user = auth()->user();
                $folder = filled($data['folder_id'] ?? null)
                    ? Folder::query()->where('user_id', $user->id)->whereKey((int) $data['folder_id'])->first()
                    : null;

                $subscription = $subscribe->handle($user, $data['feed_url'], $folder);

                if (filled($data['title_override'] ?? null)) {
                    $subscription->update(['title_override' => $data['title_override']]);
                }

                Notification::make()->success()
                    ->title($subscription->wasRecentlyCreated ? __('Feed added.') : __('You already follow this feed.'))
                    ->send();
            });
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
