<?php

use Illuminate\Support\Facades\Schedule;

// Queue refreshes that are due. Pending ones are skipped by RefreshDispatcher.
Schedule::command('profiles:schedule-due')->everyFiveMinutes()->withoutOverlapping();

// Horizon metrics snapshots (wait time, throughput) for the dashboard.
Schedule::command('horizon:snapshot')->everyFiveMinutes();
