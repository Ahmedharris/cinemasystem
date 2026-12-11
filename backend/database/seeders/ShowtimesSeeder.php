<?php

namespace Database\Seeders;

use App\Support\ShowtimeScheduler;
use Carbon\Carbon;
use Illuminate\Database\Seeder;

/**
 * Module 4 seed data: the standard timetable for one month of history and one week ahead
 * (4 shows per active screen per day), the same range as the front-end demo.
 * Needs movies (MoviesSeeder) and screens (VenuesSeeder). Days that already have automatic shows are skipped.
 */
class ShowtimesSeeder extends Seeder
{
    public function run(): void
    {
        for ($offset = -29; $offset <= 6; $offset++) {
            ShowtimeScheduler::generateDay(Carbon::today()->addDays($offset));
        }
    }
}
