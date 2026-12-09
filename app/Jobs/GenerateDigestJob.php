<?php

namespace App\Jobs;

use App\Models\Folder;
use App\Services\Ai\DigestGenerator;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Writes one briefing of a folder with Claude: one API call at most.
 */
class GenerateDigestJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    // thenews.ai.timeout (90 s) times two attempts, plus storing.
    public int $timeout = 240;

    public int $uniqueFor = 600;

    public function __construct(public readonly int $folderId)
    {
        $this->onQueue('default');
    }

    public function uniqueId(): string
    {
        return (string) $this->folderId;
    }

    public function handle(DigestGenerator $generator): void
    {
        $folder = Folder::query()->with('user')->find($this->folderId);

        if ($folder === null || ! $folder->digest_enabled || $folder->user === null) {
            return;
        }

        // Checked again: a run of the scheduler may have queued it twice before.
        if ($generator->isDue($folder, $folder->user)) {
            $generator->generate($folder, $folder->user);
        }
    }
}
