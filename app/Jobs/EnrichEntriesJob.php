<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\Ai\EntryEnricher;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Rates one batch of a user's new articles with Claude. Exactly one API call,
 * so the single queue worker is free again soon; while more is pending it
 * queues itself again, up to a few batches per scheduled run.
 */
class EnrichEntriesJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    // thenews.ai.timeout (90 s) times two attempts, plus storing.
    public int $timeout = 240;

    public int $uniqueFor = 600;

    public function __construct(public readonly int $userId, public readonly int $batchesLeft = 1)
    {
        $this->onQueue('default');
    }

    public function uniqueId(): string
    {
        return (string) $this->userId;
    }

    public function handle(EntryEnricher $enricher): void
    {
        $user = User::query()->find($this->userId);

        if ($user === null || ! $enricher->canRun($user)) {
            return;
        }

        if ($enricher->enrichNext($user) > 0 && $this->batchesLeft > 1 && $enricher->hasPending($user)) {
            self::dispatch($this->userId, $this->batchesLeft - 1);
        }
    }
}
