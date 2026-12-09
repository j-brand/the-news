<?php

namespace App\Console\Commands;

use App\Jobs\EnrichEntriesJob;
use App\Models\Folder;
use App\Models\User;
use App\Services\Ai\EntryEnricher;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('ai:enrich {--user= : Only this user id} {--now : Rate one batch right away instead of queueing}')]
#[Description('Let Claude rate and group new articles of folders with AI turned on')]
class EnrichEntries extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(EntryEnricher $enricher): int
    {
        $userIds = Folder::query()
            ->where('ai_enabled', true)
            ->when($this->option('user'), fn ($query, $id) => $query->where('user_id', (int) $id))
            ->distinct()
            ->pluck('user_id');

        foreach (User::query()->whereKey($userIds)->get() as $user) {
            if (! $enricher->canRun($user) || ! $enricher->hasPending($user)) {
                continue;
            }

            if ($this->option('now')) {
                $this->components->info("User {$user->id}: rated {$enricher->enrichNext($user)} entries.");
            } else {
                EnrichEntriesJob::dispatch($user->id, (int) config('thenews.ai.max_batches_per_run'));
            }
        }

        return self::SUCCESS;
    }
}
