<?php

namespace App\Console\Commands;

use App\Jobs\GenerateDigestJob;
use App\Jobs\GenerateMyFeedDigestJob;
use App\Models\Folder;
use App\Models\User;
use App\Services\Ai\DigestGenerator;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('ai:digest {--folder= : Only this folder id} {--my-feed : Only the briefings of "my feed"} {--now : Write the briefing right away, also when it is not due}')]
#[Description('Let Claude write the briefings of folders and of "my feed" that are due')]
class GenerateDigests extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(DigestGenerator $generator): int
    {
        if (! $this->option('my-feed')) {
            $this->folders($generator);
        }

        if (! $this->option('folder')) {
            $this->myFeeds($generator);
        }

        return self::SUCCESS;
    }

    private function folders(DigestGenerator $generator): void
    {
        $folders = Folder::query()
            ->with('user')
            ->where('digest_enabled', true)
            ->when($this->option('folder'), fn ($query, $id) => $query->whereKey((int) $id))
            ->get();

        foreach ($folders as $folder) {
            if ($folder->user === null || ! $generator->canRun($folder->user)) {
                continue;
            }

            if ($this->option('now')) {
                $digest = $generator->generate($folder, $folder->user);
                $this->components->info($digest === null
                    ? "Folder {$folder->id}: no briefing written."
                    : "Folder {$folder->id}: briefing with ".count($digest->items).' points.');
            } elseif ($generator->isDue($folder, $folder->user)) {
                GenerateDigestJob::dispatch($folder->id);
            }
        }
    }

    private function myFeeds(DigestGenerator $generator): void
    {
        $users = User::query()->get()
            ->filter(fn (User $user): bool => $user->aiSettings()['my_feed_digest'] && $generator->canRun($user));

        foreach ($users as $user) {
            if ($this->option('now')) {
                $digest = $generator->generate(null, $user);
                $this->components->info($digest === null
                    ? "My feed of user {$user->id}: no briefing written."
                    : "My feed of user {$user->id}: briefing with ".count($digest->items).' points.');
            } elseif ($generator->isDue(null, $user)) {
                GenerateMyFeedDigestJob::dispatch($user->id);
            }
        }
    }
}
