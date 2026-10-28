<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('feeds:dispatch-due')->everyMinute()->withoutOverlapping();
Schedule::command('entries:purge')->dailyAt('03:30')->withoutOverlapping();
Schedule::command('maintenance:prune')->dailyAt('03:45');
Schedule::command('queue:prune-failed --hours=168')->daily();
