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

    /**
     * Queues the full text for those of these entries that have none yet
     * (e.g. marked "read later", so they are complete offline). After the
     * commit, so the job sees the change.
     *
     * @param  list<int>  $entryIds
     */
    public static function queueMissing(array $entryIds): void
    {
        if ($entryIds === []) {
            return;
        }

        Entry::query()
            ->whereKey($entryIds)
            ->where('full_status', 'none')
            ->whereNotNull('url')
            ->pluck('id')
            ->each(fn (int $id) => self::dispatch($id)->afterCommit());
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
