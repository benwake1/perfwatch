<?php

use Illuminate\Support\Facades\Schedule;

// Move buffered beacons from Redis into ClickHouse.
// The lock expires after a minute, so a flush killed mid-run (e.g. by a deploy) can't block ingest for the 24-hour default.
Schedule::command('perf:flush')->everyTenSeconds()->withoutOverlapping(1);

// Pull CrUX history for every site and its competitors once a day.
Schedule::command('perf:crux')->dailyAt('04:17')->withoutOverlapping();

// "Pull CrUX now" from the dashboard: picked up within a minute.
Schedule::command('perf:crux --if-requested')->everyMinute()->withoutOverlapping();

// Queue scheduled lab tests; each site sets its own interval.
Schedule::command('perf:lab')->everyFifteenMinutes()->withoutOverlapping();

// Google PageSpeed Insights for sites that turned it on: daily, plus "Run tests now".
// In the background, so slow PSI calls never hold up the beacon flush.
Schedule::command('perf:psi')->dailyAt('05:07')->withoutOverlapping()->runInBackground();
Schedule::command('perf:psi --if-requested')->everyMinute()->withoutOverlapping()->runInBackground();

// Weekly summary email for people who turned it on (Monday morning, UTC).
Schedule::command('perf:digest')->weeklyOn(1, '07:30')->withoutOverlapping();

// Nightly backup (skipped if the server's own cron already made one), plus "Back up now".
Schedule::command('perf:backup --if-stale')->dailyAt('03:47')->withoutOverlapping()->runInBackground();
Schedule::command('perf:backup --if-requested')->everyMinute()->withoutOverlapping()->runInBackground();
