<?php

namespace App\Filament\Pages;

use App\Enums\NavigationGroup;
use App\Jobs\ImportArchiveJob;
use App\Models\User;
use App\Services\Archive\ArchiveExporter;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

/**
 * Archive of saved articles: export (Google Reader JSON, HTML) and import
 * (Inoreader exports or an own export). Subscriptions are exported and
 * imported as OPML on the feeds page.
 */
class ImportExport extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArchiveBox;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::System;

    protected static ?int $navigationSort = 20;

    public static function getNavigationLabel(): string
    {
        return __('Import and export');
    }

    public function getTitle(): string
    {
        return __('Import and export');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Saved articles'))
                ->description(__('Starred, read-later and tagged articles with their content and tags.'))
                ->schema([
                    Text::make(__('The JSON file uses the Google Reader format that Inoreader also exports; it can be imported here again. The HTML file is for reading and archiving.')),
                ])
                ->headerActions([$this->exportJsonAction(), $this->exportHtmlAction()]),
            Section::make(__('Import from Inoreader'))
                ->description(__('In Inoreader: Preferences → Import/Export → export starred articles or a tag as JSON. Import your subscriptions as OPML on the feeds page first.'))
                ->schema([
                    Text::make(__('Importing twice does not create duplicates; stars and tags are only added, never removed.')),
                    Text::make(fn () => $this->lastImportSummary())->visible(fn () => $this->lastImportSummary() !== null),
                ])
                ->headerActions([$this->importAction()]),
        ]);
    }

    public function exportJsonAction(): Action
    {
        return Action::make('exportJson')
            ->label(__('Download JSON'))
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->action(fn (ArchiveExporter $exporter): StreamedResponse => response()->streamDownload(
                fn () => $exporter->writeJson($this->user()),
                'the-news-'.now()->format('Y-m-d').'.json',
                ['Content-Type' => 'application/json; charset=UTF-8'],
            ));
    }

    public function exportHtmlAction(): Action
    {
        return Action::make('exportHtml')
            ->label(__('Download HTML'))
            ->icon(Heroicon::OutlinedDocumentText)
            ->color('gray')
            ->action(fn (ArchiveExporter $exporter): StreamedResponse => response()->streamDownload(
                fn () => $exporter->writeHtml($this->user()),
                'the-news-'.now()->format('Y-m-d').'.html',
                ['Content-Type' => 'text/html; charset=UTF-8'],
            ));
    }

    public function importAction(): Action
    {
        return Action::make('import')
            ->label(__('Import JSON'))
            ->icon(Heroicon::OutlinedArrowUpTray)
            ->schema([
                FileUpload::make('file')
                    ->label(__('JSON file'))
                    ->acceptedFileTypes(['application/json', 'text/plain'])
                    ->required()
                    ->storeFiles(false)
                    ->maxSize(12288),
            ])
            ->action(function (array $data): void {
                /** @var TemporaryUploadedFile $file */
                $file = $data['file'];

                ImportArchiveJob::dispatch($this->user()->id, (string) $file->store('imports'));

                Notification::make()->success()
                    ->title(__('Import started.'))
                    ->body(__('The result appears on this page when it is done.'))
                    ->send();
            });
    }

    private function lastImportSummary(): ?string
    {
        $result = ImportArchiveJob::lastResultFor($this->user()->id);

        if ($result === null) {
            return null;
        }

        $when = CarbonImmutable::parse($result['finished_at'])->timezone($this->user()->timezone ?: config('app.timezone'))->format('d.m.Y H:i');

        return isset($result['error'])
            ? __('Last import (:date) failed: :error', ['date' => $when, 'error' => $result['error']])
            : __('Last import (:date): :imported new, :updated already there, :skipped skipped.', [
                'date' => $when,
                'imported' => $result['imported'] ?? 0,
                'updated' => $result['updated'] ?? 0,
                'skipped' => $result['skipped'] ?? 0,
            ]);
    }

    private function user(): User
    {
        /** @var User $user */
        $user = auth()->user();

        return $user;
    }
}
