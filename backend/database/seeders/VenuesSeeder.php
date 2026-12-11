<?php

namespace Database\Seeders;

use App\Http\Controllers\VenueController;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Module 3 seed data: seat categories, the six demo screens and their seats.
 * Screen and seat ids match the front-end demo data (seat ids run 1.. screen by screen),
 * so the demo showtimes and bookings that are not connected yet keep pointing at the right seats.
 * Needs the cinemas from UsersSeeder. Safe to run more than once.
 */
class VenuesSeeder extends Seeder
{
    public function run(): void
    {
        $categories = [[1, 'Standard', 1.00], [2, 'Premium', 1.25], [3, 'VIP', 1.60]];
        foreach ($categories as [$id, $name, $multiplier]) {
            DB::insert(
                'INSERT INTO seat_category (seat_category_id, category_name, price_multiplier) VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE category_name = VALUES(category_name)',
                [$id, $name, $multiplier]
            );
        }

        // id, cinema, name, type, rows, columns
        $screens = [
            [1, 1, 'Screen 1', 'STANDARD', 8, 12],
            [2, 1, 'Screen 2 IMAX', 'IMAX', 10, 14],
            [3, 2, 'Screen 1 3D', '3D', 8, 12],
            [4, 2, 'Screen 2 VIP', 'VIP', 6, 8],
            [5, 3, 'Screen 1', 'STANDARD', 8, 12],
            [6, 3, 'Screen 2 3D', '3D', 8, 12],
        ];
        foreach ($screens as [$id, $cinemaId, $name, $type, $rows, $cols]) {
            DB::insert(
                "INSERT INTO screen (screen_id, cinema_id, screen_name, screen_type, screen_status, rows_count, columns_count, total_seats)
                 VALUES (?, ?, ?, ?, 'ACTIVE', ?, ?, ?)
                 ON DUPLICATE KEY UPDATE cinema_id = VALUES(cinema_id), screen_name = VALUES(screen_name),
                    screen_type = VALUES(screen_type), rows_count = VALUES(rows_count),
                    columns_count = VALUES(columns_count), total_seats = VALUES(total_seats)",
                [$id, $cinemaId, $name, $type, $rows, $cols, $rows * $cols]
            );
        }

        // Seats of the demo screens are rebuilt with the expected ids, but only while nothing has been booked yet.
        $booked = DB::selectOne('SELECT COUNT(*) AS n FROM booking_seat')->n;
        if ((int) $booked === 0) {
            DB::delete('DELETE FROM seat WHERE screen_id BETWEEN 1 AND 6');
        }

        $seatId = 0;
        foreach ($screens as [$id, , , $type, $rows, $cols]) {
            for ($r = 0; $r < $rows; $r++) {
                $category = VenueController::categoryForRow($type, $r, $rows);
                for ($n = 1; $n <= $cols; $n++) {
                    $seatId++;
                    DB::insert(
                        "INSERT IGNORE INTO seat (seat_id, screen_id, seat_category_id, row_label, seat_number, seat_status)
                         VALUES (?, ?, ?, ?, ?, 'ACTIVE')",
                        [$seatId, $id, $category, chr(65 + $r), $n]
                    );
                }
            }
        }
    }
}
