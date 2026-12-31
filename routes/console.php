<?php

use App\Support\OperationsStatus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

Schedule::command('feeds:dispatch-due')->everyMinute()->withoutOverlapping();
// Nightly jobs before 03:00 UTC: the-tutor on the same VPS backs up, cleans up and syncs (Mondays, up to 1 GB) from 03:30.
// The periodic jobs below skip that window and 02:15 (database backup).
Schedule::command('entries:expire')->cron('5,20,35,50 * * * *')->unlessBetween('03:30', '04:30')->withoutOverlapping();
Schedule::command('ai:enrich')->everyTenMinutes()->unlessBetween('03:30', '04:30')->withoutOverlapping();
Schedule::command('ai:digest')->cron('10,25,40,55 * * * *')->unlessBetween('03:30', '04:30')->withoutOverlapping();
// The cinema publishes its programme during the day; these do nothing without a cinema (config thenews.cinema).
Schedule::command('cinema:refresh')->cron('20 5,9,13,17 * * *')->withoutOverlapping();
Schedule::command('cinema:releases')->dailyAt('01:40')->withoutOverlapping();
Schedule::command('cinema:notify')->everyFifteenMinutes()->unlessBetween('02:00', '04:30')->withoutOverlapping();
Schedule::command('entries:purge')->dailyAt('02:30')->withoutOverlapping();
Schedule::command('maintenance:prune')->dailyAt('02:45');
Schedule::command('queue:prune-failed --hours=168')->daily();
Schedule::command('websub:renew')->dailyAt('02:50');
// Shown on the admin dashboard: when did the scheduler last run?
Schedule::call(fn () => Cache::put(OperationsStatus::HEARTBEAT_KEY, now()->toIso8601String(), 3600))
    ->everyMinute()
    ->name('scheduler-heartbeat');
