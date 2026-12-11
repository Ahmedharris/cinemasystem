<?php

namespace Database\Seeders;

use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Module 9 sample data: a month of sales history so the dashboard and the reports have something to show.
 *
 * It writes real rows into booking, booking_seat, ticket, payment, food_order and order_detail for the shows of the
 * last 30 days (and the next 24 hours): web and counter sales, a few cancelled bookings with refunds, expired holds,
 * failed payment attempts, promo codes, food pre-orders and checked-in tickets. The numbers are random but fixed
 * (the same on every run), and every row obeys the same rules as the Booking module (one ticket per seat, prices
 * copied from showtime_price, a seat is never sold twice for a show).
 *
 * It only runs while the booking table is empty, so it never touches real bookings.
 * Demo data only: do not run it on a production database.
 */
class HistorySeeder extends Seeder
{
    private const ALNUM = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    private array $usedRefs = [];

    private array $usedCodes = [];

    private int $txn = 100000000;

    public function run(): void
    {
        if ((int) DB::selectOne('SELECT COUNT(*) AS n FROM booking')->n > 0) {
            return;
        }
        mt_srand(20261212);

        $customers = array_map(fn ($r) => (int) $r->user_id, DB::select("SELECT user_id FROM user_account WHERE role = 'CUSTOMER' AND account_status = 'ACTIVE' ORDER BY user_id"));
        if (! $customers) {
            return;
        }
        $staff = []; // cinema_id => [box office user ids] (managers when there is no box office)
        foreach (DB::select("SELECT user_id, role, cinema_id FROM user_account WHERE role IN ('BOX_OFFICE', 'MANAGER') AND account_status = 'ACTIVE' AND cinema_id IS NOT NULL ORDER BY role = 'BOX_OFFICE' DESC, user_id") as $u) {
            $staff[(int) $u->cinema_id][] = (int) $u->user_id;
        }
        $promos = DB::select("SELECT promotion_id, discount_type, discount_value, max_discount, min_order_amount FROM promotion WHERE is_active = 1 ORDER BY promotion_id LIMIT 4");
        $food = DB::select("SELECT food_item_id, current_price FROM food_item WHERE availability_status = 'AVAILABLE' ORDER BY food_item_id");

        $seatsOf = []; // screen_id => [[seat_id, category_id], ...]
        foreach (DB::select("SELECT seat_id, screen_id, seat_category_id FROM seat WHERE seat_status = 'ACTIVE' ORDER BY seat_id") as $s) {
            $seatsOf[(int) $s->screen_id][] = [(int) $s->seat_id, (int) $s->seat_category_id];
        }
        $price = [];
        foreach (DB::select('SELECT showtime_id, seat_category_id, price FROM showtime_price') as $p) {
            $price[(int) $p->showtime_id][(int) $p->seat_category_id] = (float) $p->price;
        }

        $now = Carbon::now();
        $shows = DB::select(
            "SELECT s.showtime_id, s.screen_id, s.start_time, s.end_time, sc.cinema_id
               FROM showtime s JOIN screen sc ON sc.screen_id = s.screen_id
              WHERE s.show_status IN ('ON_SALE', 'COMPLETED') AND s.start_time >= ? AND s.start_time <= ?
              ORDER BY s.start_time, s.showtime_id",
            [$now->copy()->subDays(30)->format('Y-m-d H:i:s'), $now->copy()->addDay()->format('Y-m-d H:i:s')]
        );

        $ids = [
            'booking' => $this->next('booking', 'booking_id'), 'seat' => $this->next('booking_seat', 'booking_seat_id'),
            'ticket' => $this->next('ticket', 'ticket_id'), 'payment' => $this->next('payment', 'payment_id'),
            'order' => $this->next('food_order', 'food_order_id'), 'detail' => $this->next('order_detail', 'order_detail_id'),
        ];
        $rows = ['booking' => [], 'seat' => [], 'ticket' => [], 'payment' => [], 'order' => [], 'detail' => []];

        foreach ($shows as $show) {
            $start = Carbon::parse($show->start_time);
            $future = $start->gt($now);
            $seats = $seatsOf[(int) $show->screen_id] ?? [];
            if (! $seats) {
                continue;
            }
            shuffle($seats);
            $cinema = (int) $show->cinema_id;

            // fill 5%-33% of the screen (evenings and weekends are busier), fewer for shows that have not started
            $fill = 0.05 + mt_rand(0, 200) / 1000 + ($start->hour >= 18 ? 0.08 : 0) + ($start->isWeekend() ? 0.05 : 0);
            $target = (int) floor(count($seats) * $fill * ($future ? 0.5 : 1));
            $soldSeats = 0;
            $cursor = 0;

            while ($soldSeats < $target && $cursor < count($seats)) {
                $take = min(mt_rand(1, 4), $target - $soldSeats, count($seats) - $cursor);
                $picked = array_slice($seats, $cursor, $take);
                $cursor += $take;
                $soldSeats += $take;

                // what happened to this booking
                $roll = mt_rand(1, 100);
                $status = $future || $roll <= 85 ? 'CONFIRMED' : ($roll <= 94 ? 'CANCELLED' : 'EXPIRED');
                $counter = ! $future && $status !== 'EXPIRED' && mt_rand(1, 100) <= 30;
                $sellers = $staff[$cinema] ?? [];
                if ($counter && ! $sellers) {
                    $counter = false;
                }
                $seller = $counter ? $sellers[array_rand($sellers)] : null;
                $userId = $counter ? null : $customers[array_rand($customers)];

                $bookedAt = $counter
                    ? $start->copy()->subMinutes(mt_rand(5, 90))
                    : $start->copy()->subMinutes(mt_rand(180, 4320));
                if ($bookedAt->gt($now)) {
                    $bookedAt = $now->copy()->subMinutes(mt_rand(10, 600));
                }

                $ticketSubtotal = 0.0;
                foreach ($picked as [, $category]) {
                    $ticketSubtotal += $price[(int) $show->showtime_id][$category] ?? 800.0;
                }

                // food pre-order
                $foodLines = [];
                $foodTotal = 0.0;
                if ($food && mt_rand(1, 100) <= ($counter ? 40 : 30)) {
                    foreach ((array) array_rand($food, min(count($food), mt_rand(1, 3))) as $k) {
                        $qty = mt_rand(1, 3);
                        $foodLines[] = [(int) $food[$k]->food_item_id, $qty, (float) $food[$k]->current_price];
                        $foodTotal += $qty * (float) $food[$k]->current_price;
                    }
                }

                // promo code (web bookings only)
                $promoId = null;
                $discount = 0.0;
                if (! $counter && $promos && $status !== 'EXPIRED' && mt_rand(1, 100) <= 18) {
                    $p = $promos[array_rand($promos)];
                    $sub = $ticketSubtotal + $foodTotal;
                    if ($sub >= (float) $p->min_order_amount) {
                        $d = $p->discount_type === 'PERCENT' ? round($sub * (float) $p->discount_value / 100) : (float) $p->discount_value;
                        if ($p->max_discount !== null) {
                            $d = min($d, (float) $p->max_discount);
                        }
                        $promoId = (int) $p->promotion_id;
                        $discount = min($d, $sub - 1);
                    }
                }
                $total = $ticketSubtotal + $foodTotal - $discount;

                $bookingId = $ids['booking']++;
                $method = $counter ? (mt_rand(1, 100) <= 70 ? 'CASH' : 'CARD') : ['CARD', 'CARD', 'CARD', 'EASYPAISA', 'JAZZCASH'][mt_rand(0, 4)];
                $cancelledAt = $status === 'CANCELLED' ? $bookedAt->copy()->addMinutes(mt_rand(30, 600)) : null;
                if ($cancelledAt && $cancelledAt->gt($start->copy()->subHours(2))) {
                    $cancelledAt = $start->copy()->subHours(mt_rand(3, 5));
                    if ($cancelledAt->lt($bookedAt)) {
                        $cancelledAt = $bookedAt->copy()->addMinutes(5);
                    }
                }

                $rows['booking'][] = [
                    $bookingId, $this->reference(), $userId, $counter ? '03'.mt_rand(0, 4).mt_rand(0, 9).'-'.mt_rand(1000000, 9999999) : null,
                    (int) $show->showtime_id, $counter ? 'COUNTER' : 'WEB', $seller, $promoId, $ticketSubtotal, $foodTotal, $discount, $total, $status,
                    $this->stamp($bookedAt), $status === 'EXPIRED' ? $this->stamp($bookedAt->copy()->addMinutes(10)) : null, $cancelledAt ? $this->stamp($cancelledAt) : null,
                ];

                // seats and tickets (EXPIRED holds keep their seats as history; they are no longer reserved)
                $seatStatus = $status === 'CONFIRMED' ? 'CONFIRMED' : ($status === 'CANCELLED' ? 'CANCELLED' : 'EXPIRED');
                $checker = $sellers ? $sellers[array_rand($sellers)] : null;
                foreach ($picked as [$seatId, $category]) {
                    $bsId = $ids['seat']++;
                    $rows['seat'][] = [$bsId, $bookingId, (int) $show->showtime_id, (int) $show->screen_id, $seatId, $price[(int) $show->showtime_id][$category] ?? 800.0, $seatStatus, null];
                    if ($status === 'EXPIRED') {
                        continue;
                    }
                    $used = ! $future && $status === 'CONFIRMED' && mt_rand(1, 100) <= 93;
                    $ticketStatus = $status === 'CANCELLED' ? 'CANCELLED' : ($used ? 'USED' : 'VALID');
                    $rows['ticket'][] = [
                        $ids['ticket']++, $bsId, $this->code(), $ticketStatus, $this->stamp($bookedAt->copy()->addMinutes(2)),
                        $used ? $this->stamp($start->copy()->subMinutes(mt_rand(3, 25))) : null, $used ? $checker : null,
                    ];
                }

                // payments: an occasional declined attempt first, then the payment; a refund when the booking was cancelled
                if ($status !== 'EXPIRED') {
                    $paidAt = $bookedAt->copy()->addMinutes(2);
                    if (! $counter && mt_rand(1, 100) <= 5) {
                        $rows['payment'][] = [$ids['payment']++, $bookingId, 'PAYMENT', $total, $method, 'FAILED', $this->txnRef('TXN'), null, $this->stamp($bookedAt->copy()->addMinute()), null];
                    }
                    $rows['payment'][] = [$ids['payment']++, $bookingId, 'PAYMENT', $total, $method, 'SUCCESS', $this->txnRef($method === 'CASH' ? 'CSH' : 'TXN'), $seller, $this->stamp($paidAt), $this->stamp($paidAt)];
                    if ($status === 'CANCELLED') {
                        $rows['payment'][] = [$ids['payment']++, $bookingId, 'REFUND', $total, $method, 'SUCCESS', $this->txnRef('RF'), null, $this->stamp($cancelledAt), $this->stamp($cancelledAt)];
                    }
                }

                // food order
                if ($foodLines) {
                    $orderId = $ids['order']++;
                    $orderStatus = $status === 'CONFIRMED' ? ($future ? 'PLACED' : (mt_rand(1, 100) <= 92 ? 'COLLECTED' : 'READY')) : 'CANCELLED';
                    $rows['order'][] = [$orderId, $bookingId, $this->stamp($bookedAt->copy()->addMinute()), $orderStatus, $foodTotal];
                    foreach ($foodLines as [$foodId, $qty, $unit]) {
                        $rows['detail'][] = [$ids['detail']++, $orderId, $foodId, $qty, $unit];
                    }
                }
            }
        }

        DB::transaction(function () use ($rows) {
            $this->insert('booking', ['booking_id', 'booking_reference', 'user_id', 'guest_phone', 'showtime_id', 'booking_channel', 'sold_by_user_id', 'promotion_id',
                'ticket_subtotal', 'food_subtotal', 'discount_amount', 'total_amount', 'booking_status', 'booking_time', 'payment_deadline', 'cancelled_at'], $rows['booking']);
            $this->insert('booking_seat', ['booking_seat_id', 'booking_id', 'showtime_id', 'screen_id', 'seat_id', 'seat_price', 'seat_status', 'hold_expires_at'], $rows['seat']);
            $this->insert('ticket', ['ticket_id', 'booking_seat_id', 'ticket_code', 'ticket_status', 'issued_at', 'checked_in_at', 'checked_in_by_user_id'], $rows['ticket']);
            $this->insert('payment', ['payment_id', 'booking_id', 'payment_type', 'amount', 'payment_method', 'payment_status', 'transaction_reference', 'processed_by_user_id', 'created_at', 'paid_at'], $rows['payment']);
            $this->insert('food_order', ['food_order_id', 'booking_id', 'order_time', 'order_status', 'total_amount'], $rows['order']);
            $this->insert('order_detail', ['order_detail_id', 'food_order_id', 'food_item_id', 'quantity', 'unit_price'], $rows['detail']);
        });
    }

    /* ------------------------------------------------------------------------- helpers */

    private function next(string $table, string $key): int
    {
        return (int) DB::selectOne("SELECT COALESCE(MAX($key), 0) + 1 AS n FROM $table")->n;
    }

    private function stamp(Carbon $t): string
    {
        return $t->format('Y-m-d H:i:s');
    }

    private function random(int $length): string
    {
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= self::ALNUM[mt_rand(0, strlen(self::ALNUM) - 1)];
        }

        return $out;
    }

    private function reference(): string
    {
        do {
            $ref = 'CM'.$this->random(8);
        } while (isset($this->usedRefs[$ref]));
        $this->usedRefs[$ref] = true;

        return $ref;
    }

    private function code(): string
    {
        do {
            $code = $this->random(16);
        } while (isset($this->usedCodes[$code]));
        $this->usedCodes[$code] = true;

        return $code;
    }

    private function txnRef(string $prefix): string
    {
        return $prefix.(++$this->txn);
    }

    /** Multi-row INSERT in chunks (thousands of single inserts would be slow). */
    private function insert(string $table, array $columns, array $rows): void
    {
        $marks = '('.implode(', ', array_fill(0, count($columns), '?')).')';
        foreach (array_chunk($rows, 300) as $chunk) {
            DB::insert(
                "INSERT INTO $table (".implode(', ', $columns).') VALUES '.implode(', ', array_fill(0, count($chunk), $marks)),
                array_merge(...$chunk)
            );
        }
    }
}
