<?php

use Illuminate\Support\Facades\Schedule;

// Production needs the scheduler running every minute: `php artisan schedule:run` (cron / Task Scheduler).

// Pre-create number counters for this year and next (avoids first-use races on 1 January).
Schedule::command('app:sync-sequences')->dailyAt('00:05');

// Morning stock email: low, expiring soon, expired (M12-05).
Schedule::command('app:stock-alerts')->dailyAt('07:00');

// Remove uploaded import files and error files after the keep period (M14-03).
Schedule::command('app:prune-import-files')->dailyAt('02:30');
