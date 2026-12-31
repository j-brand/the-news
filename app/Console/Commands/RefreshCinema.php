<?php

namespace App\Console\Commands;

use App\Jobs\RefreshCinemaProgramJob;
use App\Services\Cinema\CinemaSettings;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('cinema:refresh')]
#[Description('Queue reading the programme and preview of the configured cinema')]
class RefreshCinema extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(CinemaSettings $cinema): int
    {
        if ($cinema->enabled()) {
            RefreshCinemaProgramJob::dispatch();
        }

        return self::SUCCESS;
    }
}
