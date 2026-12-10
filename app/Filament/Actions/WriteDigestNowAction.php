<?php

namespace App\Filament\Actions;

use App\Jobs\GenerateDigestJob;
use App\Jobs\GenerateMyFeedDigestJob;
use App\Models\Folder;
use App\Models\User;
use App\Services\Ai\DigestGenerator;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;

/**
 * Writes a briefing right away instead of at the next digest time: on a
 * folder's row for that folder, elsewhere for "my feed". Queued, so the page
 * does not wait for Claude; the reader shows it once it is written.
 */
class WriteDigestNowAction extends Action
{
    public static function getDefaultName(): ?string
    {
        return 'writeDigestNow';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('Write digest now'))
            ->icon(Heroicon::OutlinedDocumentText)
            ->action(fn (?Model $record) => self::queue($record instanceof Folder ? $record : null));
    }

    private static function queue(?Folder $folder): void
    {
        $user = auth()->user();

        if (! $user instanceof User || ($folder !== null && $folder->user_id !== $user->id)) {
            return;
        }

        if (! app(DigestGenerator::class)->canRun($user)) {
            Notification::make()->danger()
                ->title(__('No digest possible: the API key is missing or the monthly budget is used up.'))
                ->send();

            return;
        }

        if ($folder !== null) {
            GenerateDigestJob::dispatch($folder->id, now: true);
        } else {
            GenerateMyFeedDigestJob::dispatch($user->id, now: true);
        }

        Notification::make()->success()
            ->title(__('The digest is being written.'))
            ->body(__('It appears in the reader in a minute or two, if new articles arrived since the last one.'))
            ->send();
    }
}
