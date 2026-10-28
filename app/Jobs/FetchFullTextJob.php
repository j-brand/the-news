<?php

namespace App\Jobs;

use App\Models\Entry;
use App\Services\FullText\FullTextFetcher;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Loads the full article for an entry of a feed with "always load full text".
 */
class FetchFullTextJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 90;

    public int $uniqueFor = 180;

    public function __construct(public readonly int $entryId)
    {
        $this->onQueue('fulltext');
    }

    public function uniqueId(): string
    {
        return (string) $this->entryId;
    }

    public function handle(FullTextFetcher $fetcher): void
    {
        $entry = Entry::find($this->entryId);

        if ($entry !== null && $entry->full_status === 'none') {
            $fetcher->fetch($entry);
        }
    }
}
