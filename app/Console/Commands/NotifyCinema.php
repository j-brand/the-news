<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Cinema\CinemaNotifier;
use App\Services\Cinema\CinemaSettings;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('cinema:notify')]
#[Description('Announce showtimes and releases of films on the users\' lists, and the new films of the week')]
class NotifyCinema extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(CinemaSettings $cinema, CinemaNotifier $notifier): int
    {
        if ($cinema->enabled()) {
            User::query()->whereHas('pushSubscriptions')->get()->each($notifier->notify(...));
        }

        return self::SUCCESS;
    }
}
