<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Builds the standard daily timetable: every active screen plays four shows a day
 * (11:30, 14:45, 18:00, 21:15) and the NOW_SHOWING movies rotate over the slots.
 * These automatic shows have created_by = NULL; shows scheduled by staff carry the staff member's id.
 */
class ShowtimeScheduler
{
    public const SLOTS = ['11:30', '14:45', '18:00', '21:15'];
    public const BASE_PRICE = ['STANDARD' => 800, '3D' => 1000, 'IMAX' => 1400, 'VIP' => 1800];
    public const BREAK_MINUTES = 15; // cleaning time added after every movie

    /** Make sure today and the next $days days have their automatic shows. */
    public static function ensureUpcoming(int $days = 7): int
    {
        $created = 0;
        for ($i = 0; $i <= $days; $i++) {
            $created += self::generateDay(Carbon::today()->addDays($i));
        }

        return $created;
    }

    /** Creates the automatic shows of one day (skipped when that day already has them). Returns the number created. */
    public static function generateDay(Carbon $date): int
    {
        $date = $date->copy()->startOfDay();
        $from = $date->format('Y-m-d H:i:s');
        $to = $date->copy()->addDay()->format('Y-m-d H:i:s');

        $already = DB::selectOne(
            'SELECT showtime_id FROM showtime WHERE created_by IS NULL AND start_time >= ? AND start_time < ? LIMIT 1',
            [$from, $to]
        );
        if ($already) {
            return 0;
        }

        $movies = DB::select(
            "SELECT movie_id, duration_minutes, language FROM movie WHERE movie_status = 'NOW_SHOWING' ORDER BY movie_id"
        );
        if (! $movies) {
            return 0;
        }
        $screens = DB::select('SELECT screen_id, screen_type, screen_status FROM screen ORDER BY screen_id');

        return self::scheduleScreens($date, $screens, $movies);
    }

    /** Fill just the supplied screens. Newly seeded halls can coexist with an existing timetable. */
    public static function scheduleScreens(Carbon $date, array $screens, array $movies): int
    {
        if (! $movies) {
            return 0;
        }
        $categories = DB::select('SELECT seat_category_id, price_multiplier FROM seat_category ORDER BY seat_category_id');

        $dayNo = intdiv($date->timestamp, 86400);
        $now = Carbon::now();
        $created = 0;

        foreach ($screens as $si => $screen) {
            if ($screen->screen_status !== 'ACTIVE') {
                continue;
            }
            foreach (self::SLOTS as $ti => $slot) {
                $movie = $movies[($si * 2 + $ti + $dayNo) % count($movies)];
                [$h, $m] = array_map('intval', explode(':', $slot));
                $start = $date->copy()->setTime($h, $m);
                $end = $start->copy()->addMinutes($movie->duration_minutes + self::BREAK_MINUTES);

                $clash = DB::selectOne(
                    "SELECT showtime_id FROM showtime
                      WHERE screen_id = ? AND show_status <> 'CANCELLED' AND start_time < ? AND end_time > ? LIMIT 1",
                    [$screen->screen_id, $end->format('Y-m-d H:i:s'), $start->format('Y-m-d H:i:s')]
                );
                if ($clash) {
                    continue;
                }

                $base = self::BASE_PRICE[$screen->screen_type];
                $subtitle = $movie->language === 'English' ? ($ti % 2 === 0 ? 'Urdu' : null) : 'English';
                DB::insert(
                    'INSERT INTO showtime (movie_id, screen_id, start_time, end_time, audio_language, subtitle_language, base_price, show_status, created_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, NULL)',
                    [
                        $movie->movie_id, $screen->screen_id, $start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s'),
                        $movie->language, $subtitle, $base, $end->lt($now) ? 'COMPLETED' : 'ON_SALE',
                    ]
                );
                $showId = (int) DB::getPdo()->lastInsertId();
                foreach ($categories as $category) {
                    DB::insert(
                        'INSERT INTO showtime_price (showtime_id, seat_category_id, price) VALUES (?, ?, ?)',
                        [$showId, $category->seat_category_id, self::roundPrice($base * (float) $category->price_multiplier)]
                    );
                }
                $created++;
            }
        }

        return $created;
    }

    /** Prices are rounded to the nearest Rs. 10. */
    public static function roundPrice(float $price): int
    {
        return (int) (round($price / 10) * 10);
    }
}
