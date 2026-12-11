<?php

namespace App\Console\Commands;

use App\Support\ShowtimeScheduler;
use Carbon\Carbon;
use Illuminate\Console\Command;

class GenerateShowtimes extends Command
{
    protected $signature = 'showtimes:generate {--from=0 : first day, relative to today (negative = past)} {--days=7 : how many days after the first day}';

    protected $description = 'Create the standard daily timetable (4 shows per active screen) for a range of days';

    public function handle(): int
    {
        $from = (int) $this->option('from');
        $days = max(0, (int) $this->option('days'));

        $created = 0;
        for ($i = 0; $i <= $days; $i++) {
            $created += ShowtimeScheduler::generateDay(Carbon::today()->addDays($from + $i));
        }
        $this->info("Created $created showtimes.");

        return self::SUCCESS;
    }
}
