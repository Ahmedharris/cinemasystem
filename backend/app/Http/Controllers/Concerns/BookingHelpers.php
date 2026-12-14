<?php

namespace App\Http\Controllers\Concerns;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Shared rules and queries of the booking flow (Module 6):
 * seat holds, price totals, promo codes, hold expiry and the table-shaped payload sent to the front end.
 * Plain SQL on purpose, like the controllers.
 */
trait BookingHelpers
{
    protected const HOLD_MINUTES = 10;          // seats are held while the customer pays
    protected const MAX_SEATS = 8;              // per booking
    protected const CANCEL_CUTOFF_HOURS = 2;    // free cancellation until 2 hours before the show
    protected const COUNTER_GRACE_MINUTES = 20; // box office may still sell shortly after the start
    private const ALNUM = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // no look-alike characters

    protected function fail(string $message, int $status = 422): never
    {
        abort(response()->json(['message' => $message], $status));
    }

    protected function stamp(?Carbon $at = null): string
    {
        return ($at ?? Carbon::now())->format('Y-m-d H:i:s');
    }

    protected function randomCode(int $length): string
    {
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= self::ALNUM[random_int(0, strlen(self::ALNUM) - 1)];
        }

        return $out;
    }

    protected function placeholders(array $values): string
    {
        return implode(',', array_fill(0, count($values), '?'));
    }

    /* ------------------------------------------------------------------ holds */

    /** Unpaid bookings whose time ran out: release their seats and food, mark them EXPIRED. */
    protected function expireHolds(): void
    {
        $now = $this->stamp();
        DB::update(
            "UPDATE booking_seat bs JOIN booking b ON b.booking_id = bs.booking_id
                SET bs.seat_status = 'EXPIRED', bs.hold_expires_at = NULL
              WHERE b.booking_status = 'PENDING' AND b.payment_deadline < ? AND bs.seat_status = 'HELD'",
            [$now]
        );
        DB::update(
            "UPDATE food_order o JOIN booking b ON b.booking_id = o.booking_id
                SET o.order_status = 'CANCELLED'
              WHERE b.booking_status = 'PENDING' AND b.payment_deadline < ? AND o.order_status = 'PLACED'",
            [$now]
        );
        DB::update(
            "UPDATE booking SET booking_status = 'EXPIRED' WHERE booking_status = 'PENDING' AND payment_deadline < ?",
            [$now]
        );
    }

    /** Seat ids that cannot be picked for a show (held or confirmed by someone). @return int[] */
    protected function takenSeatIds(int $showtimeId, int $exceptBookingId = 0): array
    {
        return array_map(
            fn ($r) => (int) $r->seat_id,
            DB::select(
                "SELECT seat_id FROM booking_seat
                  WHERE showtime_id = ? AND seat_status IN ('HELD', 'CONFIRMED') AND booking_id <> ?",
                [$showtimeId, $exceptBookingId]
            )
        );
    }

    /** May this show still be booked? Staff get a short grace period after the start. */
    protected function isBookable(object $show, bool $staff): bool
    {
        if ($show->show_status !== 'ON_SALE') {
            return false;
        }
        $start = Carbon::parse($show->start_time);

        return $staff ? $start->copy()->addMinutes(self::COUNTER_GRACE_MINUTES)->isFuture() : $start->isFuture();
    }

    /**
     * Checks a seat choice for a show and returns the seat rows. Fails with a message when something is wrong.
     * @param int[] $seatIds
     */
    protected function checkSeatPick(object $show, array $seatIds, int $exceptBookingId): array
    {
        $seatIds = array_values(array_unique(array_map('intval', $seatIds)));
        if (! $seatIds) {
            $this->fail('Select at least one seat.');
        }
        if (count($seatIds) > self::MAX_SEATS) {
            $this->fail('You can book up to '.self::MAX_SEATS.' seats at a time.');
        }

        $seats = DB::select(
            'SELECT seat_id, seat_category_id, row_label, seat_number, seat_status
               FROM seat WHERE screen_id = ? AND seat_id IN ('.$this->placeholders($seatIds).')',
            [$show->screen_id, ...$seatIds]
        );
        if (count($seats) !== count($seatIds)) {
            $this->fail('One of the selected seats is not available.');
        }
        $taken = $this->takenSeatIds((int) $show->showtime_id, $exceptBookingId);
        foreach ($seats as $seat) {
            if ($seat->seat_status !== 'ACTIVE') {
                $this->fail('One of the selected seats is not available.');
            }
            if (in_array((int) $seat->seat_id, $taken, true)) {
                $this->fail("Seat {$seat->row_label}{$seat->seat_number} was just taken. Please choose another seat.", 409);
            }
        }

        return $seats;
    }

    /** Insert the HELD booking_seat rows (price snapshot from showtime_price). */
    protected function insertHeldSeats(int $bookingId, object $show, array $seats, string $deadline): void
    {
        $prices = [];
        foreach (DB::select('SELECT seat_category_id, price FROM showtime_price WHERE showtime_id = ?', [$show->showtime_id]) as $p) {
            $prices[(int) $p->seat_category_id] = (float) $p->price;
        }
        foreach ($seats as $seat) {
            DB::insert(
                "INSERT INTO booking_seat (booking_id, showtime_id, screen_id, seat_id, seat_price, seat_status, hold_expires_at)
                 VALUES (?, ?, ?, ?, ?, 'HELD', ?)",
                [$bookingId, $show->showtime_id, $show->screen_id, $seat->seat_id, $prices[(int) $seat->seat_category_id] ?? (float) $show->base_price, $deadline]
            );
        }
    }

    protected function newBookingReference(): string
    {
        do {
            $ref = 'CM'.$this->randomCode(8);
        } while (DB::selectOne('SELECT booking_id FROM booking WHERE booking_reference = ?', [$ref]));

        return $ref;
    }

    /* ----------------------------------------------------------------- totals */

    /** Discount of a promotion on an amount (0 when the minimum order is not reached). */
    protected function promoDiscount(object $promo, float $amount): float
    {
        if ($amount < (float) $promo->min_order_amount) {
            return 0.0;
        }
        $value = $promo->discount_type === 'PERCENT'
            ? round($amount * (float) $promo->discount_value / 100)
            : (float) $promo->discount_value;
        if ($promo->max_discount !== null) {
            $value = min($value, (float) $promo->max_discount);
        }

        return min($value, $amount);
    }

    /** Recomputes ticket, food, discount and total amounts of a booking from its rows. */
    protected function recalc(int $bookingId): void
    {
        $tickets = (float) DB::selectOne(
            "SELECT COALESCE(SUM(seat_price), 0) AS s FROM booking_seat WHERE booking_id = ? AND seat_status IN ('HELD', 'CONFIRMED')",
            [$bookingId]
        )->s;
        $food = (float) DB::selectOne(
            "SELECT COALESCE(SUM(total_amount), 0) AS s FROM food_order WHERE booking_id = ? AND order_status <> 'CANCELLED'",
            [$bookingId]
        )->s;
        $promo = DB::selectOne(
            'SELECT p.* FROM promotion p JOIN booking b ON b.promotion_id = p.promotion_id WHERE b.booking_id = ?',
            [$bookingId]
        );
        $discount = $promo ? $this->promoDiscount($promo, $tickets + $food) : 0.0;
        $total = max(0.0, $tickets + $food - $discount);

        DB::update(
            'UPDATE booking SET ticket_subtotal = ?, food_subtotal = ?, discount_amount = ?, total_amount = ? WHERE booking_id = ?',
            [$tickets, $food, $discount, $total, $bookingId]
        );
    }

    /**
     * Can this promo code be used for a booking right now? Returns [promotion row, null] or [null, message].
     * @return array{0: ?object, 1: ?string}
     */
    protected function checkPromoCode(string $code, int $bookingId, float $amount): array
    {
        $promo = DB::selectOne('SELECT * FROM promotion WHERE LOWER(promo_code) = LOWER(?)', [trim($code)]);
        if (! $promo) {
            return [null, 'This promo code is not valid.'];
        }
        $now = Carbon::now();
        if (! $promo->is_active) {
            return [null, 'This promo code is currently not active.'];
        }
        if (Carbon::parse($promo->valid_to)->lt($now)) {
            return [null, 'This promo code has expired.'];
        }
        if (Carbon::parse($promo->valid_from)->gt($now)) {
            return [null, 'This promo code is not valid yet.'];
        }
        if ($promo->usage_limit_total !== null) {
            $used = (int) DB::selectOne(
                "SELECT COUNT(*) AS n FROM booking
                  WHERE promotion_id = ? AND booking_status IN ('CONFIRMED', 'PENDING') AND booking_id <> ?",
                [$promo->promotion_id, $bookingId]
            )->n;
            if ($used >= (int) $promo->usage_limit_total) {
                return [null, 'This promo code has reached its usage limit.'];
            }
        }
        if ($amount < (float) $promo->min_order_amount) {
            return [null, 'Minimum order of Rs. '.number_format((float) $promo->min_order_amount)." required for {$promo->promo_code}."];
        }

        return [$promo, null];
    }

    /* ------------------------------------------------------------------ output */

    /**
     * The rows of one or more bookings, grouped by table, so the front end can store them as they are.
     * @param int[] $ids
     */
    protected function bundle(array $ids): array
    {
        $empty = ['bookings' => [], 'booking_seats' => [], 'tickets' => [], 'payments' => [], 'food_orders' => [], 'order_details' => [],
            'showtimes' => [], 'showtime_prices' => []];
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (! $ids) {
            return $empty;
        }
        $in = $this->placeholders($ids);

        return [
            'bookings' => DB::select(
                "SELECT b.booking_id, b.booking_reference, b.user_id, b.guest_phone, b.showtime_id, b.booking_channel, b.sold_by_user_id,
                        b.promotion_id, b.ticket_subtotal, b.food_subtotal, b.discount_amount, b.total_amount, b.booking_status,
                        b.booking_time, b.payment_deadline, b.cancelled_at, u.full_name AS customer_name, u.email AS customer_email,
                        sl.full_name AS seller_name
                   FROM booking b
                   LEFT JOIN user_account u ON u.user_id = b.user_id
                   LEFT JOIN user_account sl ON sl.user_id = b.sold_by_user_id
                  WHERE b.booking_id IN ($in) ORDER BY b.booking_time DESC, b.booking_id DESC",
                $ids
            ),
            // the shows these bookings belong to (old shows are no longer in the public timetable)
            'showtimes' => DB::select(
                "SELECT showtime_id, movie_id, screen_id, start_time, end_time, audio_language, subtitle_language,
                        base_price, show_status, created_by
                   FROM showtime WHERE showtime_id IN (SELECT showtime_id FROM booking WHERE booking_id IN ($in))",
                $ids
            ),
            'showtime_prices' => DB::select(
                "SELECT showtime_id, seat_category_id, price FROM showtime_price
                  WHERE showtime_id IN (SELECT showtime_id FROM booking WHERE booking_id IN ($in))",
                $ids
            ),
            'booking_seats' => DB::select(
                "SELECT booking_seat_id, booking_id, showtime_id, screen_id, seat_id, seat_price, seat_status, hold_expires_at
                   FROM booking_seat WHERE booking_id IN ($in) ORDER BY booking_seat_id",
                $ids
            ),
            'tickets' => DB::select(
                "SELECT t.ticket_id, t.booking_seat_id, t.ticket_code, t.ticket_status, t.issued_at, t.checked_in_at, t.checked_in_by_user_id
                   FROM ticket t JOIN booking_seat bs ON bs.booking_seat_id = t.booking_seat_id
                  WHERE bs.booking_id IN ($in) ORDER BY t.ticket_id",
                $ids
            ),
            'payments' => DB::select(
                "SELECT payment_id, booking_id, payment_type, amount, payment_method, payment_status, transaction_reference,
                        processed_by_user_id, created_at, paid_at
                   FROM payment WHERE booking_id IN ($in) ORDER BY payment_id",
                $ids
            ),
            'food_orders' => DB::select(
                "SELECT food_order_id, booking_id, order_time, order_status, total_amount
                   FROM food_order WHERE booking_id IN ($in) ORDER BY food_order_id",
                $ids
            ),
            'order_details' => DB::select(
                "SELECT d.order_detail_id, d.food_order_id, d.food_item_id, d.quantity, d.unit_price, d.line_total
                   FROM order_detail d JOIN food_order o ON o.food_order_id = d.food_order_id
                  WHERE o.booking_id IN ($in) ORDER BY d.order_detail_id",
                $ids
            ),
        ];
    }

    /** Bundle of one booking plus a 'booking' shortcut. */
    protected function bundleOf(int $bookingId): array
    {
        $bundle = $this->bundle([$bookingId]);
        $bundle['booking'] = $bundle['bookings'][0] ?? null;

        return $bundle;
    }

    /* ------------------------------------------------------- cancellation, refunds */

    protected function digits(int $length): string
    {
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= random_int(0, 9);
        }

        return $out;
    }

    /** @return array{0: float, 1: float} money paid and money already refunded */
    protected function paidAndRefunded(int $bookingId): array
    {
        $row = DB::selectOne(
            "SELECT COALESCE(SUM(CASE WHEN payment_type = 'PAYMENT' THEN amount END), 0) AS paid,
                    COALESCE(SUM(CASE WHEN payment_type = 'REFUND' THEN amount END), 0) AS refunded
               FROM payment WHERE booking_id = ? AND payment_status = 'SUCCESS'",
            [$bookingId]
        );

        return [(float) $row->paid, (float) $row->refunded];
    }

    protected function insertRefund(int $bookingId, float $amount, string $method, ?int $processedBy): void
    {
        $now = $this->stamp();
        DB::insert(
            "INSERT INTO payment (booking_id, payment_type, amount, payment_method, payment_status, transaction_reference, processed_by_user_id, created_at, paid_at)
             VALUES (?, 'REFUND', ?, ?, 'SUCCESS', ?, ?, ?, ?)",
            [$bookingId, $amount, $method, 'RF'.$this->digits(9), $processedBy, $now, $now]
        );
    }

    /**
     * Cancels a PENDING or CONFIRMED booking: refunds what was paid (net of earlier refunds), frees the seats,
     * cancels tickets and unfinished food orders. Call inside a transaction. Returns the refunded amount.
     */
    protected function cancelRows(object $booking, ?int $staffId): float
    {
        $refunded = 0.0;
        if ($booking->booking_status === 'CONFIRMED') {
            [$paid, $already] = $this->paidAndRefunded((int) $booking->booking_id);
            $net = $paid - $already;
            $original = DB::selectOne(
                "SELECT payment_method FROM payment
                  WHERE booking_id = ? AND payment_type = 'PAYMENT' AND payment_status = 'SUCCESS' ORDER BY payment_id LIMIT 1",
                [$booking->booking_id]
            );
            if ($net > 0 && $original) {
                $this->insertRefund((int) $booking->booking_id, $net, $original->payment_method, $staffId);
                $refunded = $net;
            }
        }
        DB::update("UPDATE booking SET booking_status = 'CANCELLED', cancelled_at = ? WHERE booking_id = ?", [$this->stamp(), $booking->booking_id]);
        DB::update(
            "UPDATE booking_seat SET seat_status = 'CANCELLED', hold_expires_at = NULL
              WHERE booking_id = ? AND seat_status IN ('HELD', 'CONFIRMED')",
            [$booking->booking_id]
        );
        DB::update(
            "UPDATE ticket t JOIN booking_seat bs ON bs.booking_seat_id = t.booking_seat_id
                SET t.ticket_status = 'CANCELLED'
              WHERE bs.booking_id = ? AND t.ticket_status = 'VALID'",
            [$booking->booking_id]
        );
        if ($booking->booking_status === 'CONFIRMED') {
            $restock = DB::select(
                "SELECT d.food_item_id, d.quantity
                   FROM order_detail d
                   JOIN food_order o ON o.food_order_id = d.food_order_id
                  WHERE o.booking_id = ? AND o.order_status NOT IN ('CANCELLED', 'COLLECTED')",
                [$booking->booking_id]
            );
            foreach ($restock as $line) {
                DB::update(
                    "UPDATE food_item
                        SET stock_quantity = stock_quantity + ?,
                            availability_status = 'AVAILABLE'
                      WHERE food_item_id = ?",
                    [(int) $line->quantity, $line->food_item_id]
                );
            }
        }
        DB::update("UPDATE food_order SET order_status = 'CANCELLED' WHERE booking_id = ? AND order_status <> 'COLLECTED'", [$booking->booking_id]);

        return $refunded;
    }

    /* ----------------------------------------------------------------- access */

    protected function findBooking(int $id): ?object
    {
        return DB::selectOne(
            'SELECT b.*, sc.cinema_id, s.start_time, s.end_time
               FROM booking b
               JOIN showtime s ON s.showtime_id = b.showtime_id
               JOIN screen sc ON sc.screen_id = s.screen_id
              WHERE b.booking_id = ?',
            [$id]
        );
    }

    /** Staff (not customers) may work with bookings of their own cinema; administrators with all of them. */
    protected function staffMayAccess(object $user, int $cinemaId): bool
    {
        if ($user->role === 'ADMIN') {
            return true;
        }

        return in_array($user->role, ['MANAGER', 'BOX_OFFICE'], true) && (int) $user->cinema_id === $cinemaId;
    }
}
