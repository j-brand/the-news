<?php

use App\Filament\Widgets\OperationsOverview;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

Schedule::command('feeds:dispatch-due')->everyMinute()->withoutOverlapping();
Schedule::command('entries:purge')->dailyAt('03:30')->withoutOverlapping();
Schedule::command('maintenance:prune')->dailyAt('03:45');
Schedule::command('queue:prune-failed --hours=168')->daily();
Schedule::command('websub:renew')->dailyAt('04:00');
// Shown on the admin dashboard: when did the scheduler last run?
Schedule::call(fn () => Cache::put(OperationsOverview::HEARTBEAT_KEY, now()->toIso8601String(), 3600))
    ->everyMinute()
    ->name('scheduler-heartbeat');
