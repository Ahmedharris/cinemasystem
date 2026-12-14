<?php

namespace Database\Seeders;

use App\Http\Controllers\VenueController;
use App\Support\ShowtimeScheduler;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * One-time, additive demo for an existing local QISSA catalogue.
 * php artisan db:seed --class=DemoDataSeeder
 * Never run the fixed-ID movie/venue seeders over an edited catalogue.
 */
class DemoDataSeeder extends Seeder
{
    private const CUSTOMERS = [
        'Hira Sheikh', 'Hassan Ali', 'Noor Fatima', 'Junaid Malik', 'Mahnoor Khan',
        'Zain Abbas', 'Mariam Saeed', 'Rohan Gill', 'Sana Farooq', 'Daniyal Raza',
        'Fatima Noor', 'Owais Shah', 'Areeba Ahmed', 'Talha Aslam', 'Zoya Hassan',
        'Bilal Mir', 'Iqra Hussain', 'Faraz Qureshi', 'Saba Tariq', 'Umar Siddiqui',
    ];

    private const HALLS = [
        ['Lahore', 'Gulberg Classic', 'STANDARD', 8, 12],
        ['Karachi', 'DHA Cinema 3D', '3D', 8, 12],
        ['Islamabad', 'Capital Classic', 'STANDARD', 8, 12],
        ['Lahore', 'Gulberg IMAX', 'IMAX', 10, 14],
        ['Karachi', 'DHA Premiere', 'VIP', 6, 8],
        ['Islamabad', 'Capital Cinema 3D', '3D', 8, 12],
    ];

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Sample sales are for local or test databases only.');
        }

        DB::transaction(function () {
            if (DB::selectOne("SELECT audit_id FROM audit_log WHERE entity_name = 'DemoDataSeeder'
                                AND entity_id = 'v1' AND action = 'SEED' LIMIT 1")) {
                $this->command?->info('Demo data already loaded. No rows changed.');
                return;
            }

            $branches = [];
            foreach (DB::select("SELECT cinema_id, city FROM cinema WHERE cinema_status = 'ACTIVE' ORDER BY cinema_id") as $branch) {
                $branches[$branch->city] ??= (int) $branch->cinema_id;
            }
            $movies = DB::select("SELECT movie_id, duration_minutes, language, release_date
                                  FROM movie WHERE movie_status = 'NOW_SHOWING' ORDER BY movie_id");
            if (! $movies || array_diff(array_column(self::HALLS, 0), array_keys($branches))) {
                throw new RuntimeException('Load the three QISSA branches and a now-showing catalogue first.');
            }
            if (! DB::selectOne('SELECT 1 FROM food_item LIMIT 1')) {
                $this->call(FoodSeeder::class);
            }
            if (! DB::selectOne('SELECT 1 FROM promotion LIMIT 1')) {
                $this->call(PromotionsSeeder::class);
            }

            [$customers, $staff] = $this->accounts($branches);
            $screens = $this->screens($branches);
            $today = Carbon::today();
            $shows = 0;
            for ($day = -29; $day <= 6; $day++) {
                $date = $today->copy()->addDays($day);
                $eligible = array_filter($movies, fn ($m) => $m->release_date <= $date->toDateString());
                $shows += ShowtimeScheduler::scheduleScreens($date, $screens, array_values($eligible));
            }
            if (! $shows) {
                throw new RuntimeException('No released movies available for demo showtimes.');
            }
            $ids = array_column($screens, 'screen_id');
            (new HistorySeeder)->forNewScreens($customers, $staff, $ids);
            $this->reviews($ids);
            DB::insert(
                "INSERT INTO audit_log (action, entity_name, entity_id, new_value)
                 VALUES ('SEED', 'DemoDataSeeder', 'v1', ?)",
                [json_encode(['screens' => $ids, 'showtimes' => $shows, 'booking_prefix' => 'CMDM'], JSON_THROW_ON_ERROR)]
            );
            $this->command?->info("Created {$shows} shows in ".count($ids).' new screens, with sample sales and reviews.');
        });
    }

    private function accounts(array $branches): array
    {
        // Only the five original demo logins and newly created sample customers get purchases.
        $customers = array_column(DB::select(
            "SELECT user_id FROM user_account WHERE role = 'CUSTOMER' AND account_status = 'ACTIVE'
             AND email IN ('ali.raza@example.com','sara.khan@example.com','hamza.ahmed@example.com',
                           'ayesha.malik@example.com','usman.tariq@example.com') ORDER BY user_id"
        ), 'user_id');

        // These are reporting identities, not new logins with a shared default password.
        $hash = Hash::make(bin2hex(random_bytes(32)));
        $insert = function (string $name, string $role, ?int $branch) use ($hash): int {
            DB::insert(
                'INSERT INTO user_account (full_name, email, role, cinema_id, password_hash, created_at)
                 VALUES (?, ?, ?, ?, ?, DATE_SUB(NOW(), INTERVAL 90 DAY))',
                [$name, strtolower(str_replace(' ', '.', $name)).'@demo.qissa.test', $role, $branch, $hash]
            );

            return (int) DB::getPdo()->lastInsertId();
        };
        foreach (self::CUSTOMERS as $name) {
            $customers[] = $insert($name, 'CUSTOMER', null);
        }
        $staff = [];
        foreach (['Lahore' => 'Asad Zafar', 'Karachi' => 'Saad Iqbal', 'Islamabad' => 'Amna Akram'] as $city => $name) {
            $branch = $branches[$city];
            $staff[$branch] = [$insert($name, 'BOX_OFFICE', $branch)];
        }

        return [$customers, $staff];
    }

    private function screens(array $branches): array
    {
        $screens = [];
        foreach (self::HALLS as [$city, $name, $type, $rows, $cols]) {
            DB::insert(
                'INSERT INTO screen (cinema_id, screen_name, screen_type, rows_count, columns_count, total_seats)
                 VALUES (?, ?, ?, ?, ?, ?)',
                [$branches[$city], $name, $type, $rows, $cols, $rows * $cols]
            );
            $id = (int) DB::getPdo()->lastInsertId();
            $screens[] = (object) ['screen_id' => $id, 'screen_type' => $type, 'screen_status' => 'ACTIVE'];
            for ($r = 0; $r < $rows; $r++) {
                $category = VenueController::categoryForRow($type, $r, $rows);
                for ($n = 1; $n <= $cols; $n++) {
                    DB::insert(
                        'INSERT INTO seat (screen_id, seat_category_id, row_label, seat_number) VALUES (?, ?, ?, ?)',
                        [$id, $category, chr(65 + $r), $n]
                    );
                }
            }
        }

        return $screens;
    }

    private function reviews(array $screenIds): void
    {
        $comments = [
            [5, 'The final scene was worth the wait. I would watch it again.'],
            [4, 'Strong performances and a memorable soundtrack.'],
            [3, 'A good opening, but the middle felt a little slow.'],
            [4, 'The cinematography really stands out on the big screen.'],
            [5, 'Loved the pacing. The whole audience was engaged.'],
            [3, 'Beautiful visuals, although I wanted more from the ending.'],
        ];
        $marks = implode(',', array_fill(0, count($screenIds), '?'));
        $viewers = DB::select(
            "SELECT s.movie_id, b.user_id, MIN(s.end_time) AS watched_at
               FROM booking b JOIN showtime s ON s.showtime_id = b.showtime_id
               JOIN booking_seat bs ON bs.booking_id = b.booking_id
               JOIN ticket t ON t.booking_seat_id = bs.booking_seat_id
               LEFT JOIN movie_review r ON r.movie_id = s.movie_id AND r.user_id = b.user_id
              WHERE s.screen_id IN ($marks) AND s.end_time < DATE_SUB(NOW(), INTERVAL 1 HOUR)
                AND b.booking_status = 'CONFIRMED' AND b.user_id IS NOT NULL
                AND t.ticket_status = 'USED' AND r.review_id IS NULL
              GROUP BY s.movie_id, b.user_id ORDER BY s.movie_id, watched_at, b.user_id",
            $screenIds
        );
        $counts = [];
        foreach ($viewers as $viewer) {
            $index = $counts[$viewer->movie_id] ?? 0;
            if ($index >= 3) {
                continue;
            }
            [$rating, $text] = $comments[($viewer->movie_id + $index) % count($comments)];
            DB::insert(
                'INSERT INTO movie_review (movie_id, user_id, rating, review_text, created_at)
                 VALUES (?, ?, ?, ?, DATE_ADD(?, INTERVAL 1 HOUR))',
                [$viewer->movie_id, $viewer->user_id, $rating, $text, $viewer->watched_at]
            );
            $counts[$viewer->movie_id] = $index + 1;
        }
    }
}
