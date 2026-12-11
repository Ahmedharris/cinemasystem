<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Keep the timetable filled two weeks ahead (run `php artisan schedule:work` or add a cron entry).
Schedule::command('showtimes:generate --days=14')->daily();
