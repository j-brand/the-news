<?php

namespace App\Console\Commands;

use App\Services\Retention\EntryPurger;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('entries:purge')]
#[Description('Delete entries past their retention (starred, read-later and tagged ones are kept)')]
class PurgeEntries extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(EntryPurger $purger): int
    {
        $result = $purger->purge();

        $this->components->info("Removed {$result['user_entries']} user entries and {$result['entries']} entries.");

        return self::SUCCESS;
    }
}
