<?php

namespace App\Console\Commands;

use App\Jobs\RefreshReleasesJob;
use App\Services\Cinema\CinemaSettings;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('cinema:releases')]
#[Description('Queue fetching the German film releases from Wikidata')]
class RefreshReleases extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(CinemaSettings $cinema): int
    {
        if ($cinema->enabled()) {
            RefreshReleasesJob::dispatch();
        }

        return self::SUCCESS;
    }
}
