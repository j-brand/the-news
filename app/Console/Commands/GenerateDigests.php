<?php

namespace App\Console\Commands;

use App\Jobs\GenerateDigestJob;
use App\Models\Folder;
use App\Services\Ai\DigestGenerator;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('ai:digest {--folder= : Only this folder id} {--now : Write the briefing right away, also when it is not due}')]
#[Description('Let Claude write the briefings of folders that are due')]
class GenerateDigests extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(DigestGenerator $generator): int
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

        return self::SUCCESS;
    }
}
