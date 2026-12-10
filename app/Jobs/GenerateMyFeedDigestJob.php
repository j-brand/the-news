<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\Ai\DigestGenerator;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Writes one briefing of a user's "my feed" with Claude: one API call at most.
 */
class GenerateMyFeedDigestJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    // thenews.ai.timeout (90 s) times two attempts, plus storing.
    public int $timeout = 240;

    public int $uniqueFor = 600;

    /**
     * @param  bool  $now  asked for by hand: written right away, also when no time is due
     */
    public function __construct(public readonly int $userId, public readonly bool $now = false)
    {
        $this->onQueue('default');
    }

    public function uniqueId(): string
    {
        // A briefing asked for by hand is not swallowed by a scheduled one that is still queued.
        return $this->userId.($this->now ? ':now' : '');
    }

    public function handle(DigestGenerator $generator): void
    {
        $user = User::query()->find($this->userId);

        if ($user === null || ! $user->aiSettings()['my_feed_digest']) {
            return;
        }

        // Checked again: a run of the scheduler may have queued it twice before.
        if ($this->now || $generator->isDue(null, $user)) {
            $generator->generate(null, $user);
        }
    }
}
