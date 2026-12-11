<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Module 5 seed data: the five demo promo codes (ids match the front-end demo data).
 * Dates are relative to today. Existing codes are left untouched, so re-seeding never undoes admin edits.
 */
class PromotionsSeeder extends Seeder
{
    public function run(): void
    {
        // id, code, description, type, value, max discount, min order, from (days, 00:00), to (days, 23:00), usage limit, active
        $promotions = [
            [1, 'WELCOME10', '10% off your booking (up to Rs. 500)', 'PERCENT', 10, 500, 1000, -30, 90, 500, 1],
            [2, 'FAMILY300', 'Rs. 300 off when you spend Rs. 3,000 or more', 'FLAT', 300, null, 3000, -10, 60, 200, 1],
            [3, 'STUDENT20', '20% student discount (up to Rs. 800)', 'PERCENT', 20, 800, 800, -60, 120, null, 1],
            [4, 'EIDSPECIAL', 'Eid festival offer: 25% off (up to Rs. 1,000)', 'PERCENT', 25, 1000, 1500, -120, -45, 300, 1],
            [5, 'WEEKEND15', 'Weekend special: 15% off (paused)', 'PERCENT', 15, 600, 1200, -5, 30, 100, 0],
        ];

        foreach ($promotions as [$id, $code, $description, $type, $value, $max, $min, $fromDays, $toDays, $limit, $active]) {
            DB::insert(
                'INSERT IGNORE INTO promotion (promotion_id, promo_code, description, discount_type, discount_value, max_discount,
                                               min_order_amount, valid_from, valid_to, usage_limit_total, is_active)
                 VALUES (?, ?, ?, ?, ?, ?, ?,
                         TIMESTAMP(DATE_ADD(CURDATE(), INTERVAL ? DAY), \'00:00:00\'),
                         TIMESTAMP(DATE_ADD(CURDATE(), INTERVAL ? DAY), \'23:00:00\'), ?, ?)',
                [$id, $code, $description, $type, $value, $max, $min, $fromDays, $toDays, $limit, $active]
            );
        }
    }
}
