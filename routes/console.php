<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('feeds:dispatch-due')->everyMinute()->withoutOverlapping();
