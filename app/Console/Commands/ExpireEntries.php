<?php

namespace App\Console\Commands;

use App\Services\Retention\EntryExpirer;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('entries:expire')]
#[Description('Mark unread entries as read once they are past their expiry')]
class ExpireEntries extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(EntryExpirer $expirer): int
    {
        $marked = $expirer->expire();

        $this->components->info("Marked {$marked} entries as read.");

        return self::SUCCESS;
    }
}
