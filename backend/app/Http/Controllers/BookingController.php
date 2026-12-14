<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\BookingHelpers;
use App\Http\Controllers\Concerns\LogsAudit;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Module 6 - Bookings: seat holds, food pre-order, promo code, payment, tickets, cancellation and counter sales.
 * Tables used: booking, booking_seat, ticket, payment, food_order, order_detail
 *              (+ showtime, seat, showtime_price, promotion, food_item, audit_log).
 *
 *  Public ..... GET  /api/showtimes/{id}/taken-seats
 *  Customer ... POST /api/bookings                      hold seats (PENDING, 10 minutes)
 *               PUT  /api/bookings/{id}/seats           change the held seats
 *               PUT  /api/bookings/{id}/food            food pre-order
 *               POST /api/bookings/{id}/promo           DELETE /api/bookings/{id}/promo
 *               POST /api/bookings/{id}/pay             confirm and issue tickets
 *               GET  /api/bookings/mine
 *  Any user ... GET  /api/bookings/{id}                 owner or staff of that cinema
 *               POST /api/bookings/{id}/cancel          owner or staff of that cinema
 *  Staff ...... GET  /api/bookings                      POST /api/counter/sale
 *
 * A seat can never be sold twice: the booking_seat table has a unique key on (show, seat) while the seat is
 * HELD or CONFIRMED, and every hold is created while the show row is locked.
 */
class BookingController extends Controller
{
    use BookingHelpers;
    use LogsAudit;

    private const METHODS = ['CARD', 'EASYPAISA', 'JAZZCASH', 'CASH'];
    private const MAX_OPEN_HOLDS = 3; // unpaid bookings a customer may have at the same time

    /* ------------------------------------------------- GET /api/showtimes/{id}/taken-seats */
    public function takenSeats(int $id): JsonResponse
    {
        $this->expireHolds();

        return response()->json(['taken' => $this->takenSeatIds($id)]);
    }

    /* ------------------------------------------------------------- GET /api/bookings/mine */
    public function mine(Request $request): JsonResponse
    {
        $me = $request->attributes->get('auth_user');
        $this->expireHolds();
        $ids = array_map(fn ($r) => (int) $r->booking_id, DB::select(
            'SELECT booking_id FROM booking WHERE user_id = ? ORDER BY booking_time DESC, booking_id DESC LIMIT 200',
            [$me->user_id]
        ));

        return response()->json($this->bundle($ids));
    }

    /* ------------------------------------------------------------------ GET /api/bookings */
    /** Staff list of the last N days (default 45) for their cinema; administrators see every cinema. */
    public function index(Request $request): JsonResponse
    {
        $me = $request->attributes->get('auth_user');
        $days = max(1, min(365, (int) $request->query('days', 45)));
        $this->expireHolds();

        $sql = 'SELECT b.booking_id FROM booking b
                  JOIN showtime s ON s.showtime_id = b.showtime_id
                  JOIN screen sc ON sc.screen_id = s.screen_id
                 WHERE (b.booking_time >= ? OR s.start_time >= ?)';
        $params = [$this->stamp(Carbon::now()->subDays($days)), $this->stamp(Carbon::now()->subDays($days))];
        if ($me->role !== 'ADMIN') {
            $sql .= ' AND sc.cinema_id = ?';
            $params[] = (int) $me->cinema_id;
        }
        $ids = array_map(fn ($r) => (int) $r->booking_id, DB::select($sql.' ORDER BY b.booking_time DESC', $params));

        return response()->json($this->bundle($ids));
    }

    /* -------------------------------------------------------------- GET /api/bookings/{id} */
    public function show(Request $request, int $id): JsonResponse
    {
        $this->expireHolds();
        $booking = $this->authorizedBooking($request, $id);

        return response()->json($this->bundleOf($booking->booking_id));
    }

    /* ------------------------------------------------------------- POST /api/bookings */
    /** Step 1: hold the chosen seats. */
    public function store(Request $request): JsonResponse
    {
        $me = $request->attributes->get('auth_user');
        $data = $request->validate([
            'showtime_id' => ['required', 'integer'],
            'seat_ids' => ['required', 'array', 'min:1', 'max:'.self::MAX_SEATS],
            'seat_ids.*' => ['integer'],
        ]);
        $this->expireHolds();

        $open = (int) DB::selectOne("SELECT COUNT(*) AS n FROM booking WHERE user_id = ? AND booking_status = 'PENDING'", [$me->user_id])->n;
        if ($open >= self::MAX_OPEN_HOLDS) {
            $this->fail('You already have unpaid bookings. Pay for or cancel them before holding more seats.', 429);
        }

        $bookingId = $this->createHold((int) $data['showtime_id'], $data['seat_ids'], $me->user_id, null, 'WEB', null, false);

        return response()->json($this->bundleOf($bookingId), 201);
    }

    /* ------------------------------------------------------- PUT /api/bookings/{id}/seats */
    /** The customer went back and chose other seats: swap the held seats and restart the clock. */
    public function replaceSeats(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'seat_ids' => ['required', 'array', 'min:1', 'max:'.self::MAX_SEATS],
            'seat_ids.*' => ['integer'],
        ]);
        $this->expireHolds();
        $booking = $this->ownPendingBooking($request, $id);

        DB::transaction(function () use ($booking, $data) {
            $show = $this->lockShow((int) $booking->showtime_id);
            $seats = $this->checkSeatPick($show, $data['seat_ids'], (int) $booking->booking_id);
            $deadline = $this->stamp(Carbon::now()->addMinutes(self::HOLD_MINUTES));

            DB::update(
                "UPDATE booking_seat SET seat_status = 'CANCELLED', hold_expires_at = NULL WHERE booking_id = ? AND seat_status = 'HELD'",
                [$booking->booking_id]
            );
            DB::update('UPDATE booking SET payment_deadline = ? WHERE booking_id = ?', [$deadline, $booking->booking_id]);
            $this->insertHeldSeats((int) $booking->booking_id, $show, $seats, $deadline);
            $this->recalc((int) $booking->booking_id);
        });

        return response()->json($this->bundleOf($id));
    }

    /* ------------------------------------------------------- PUT /api/bookings/{id}/food */
    /** Body: { "items": { "<food_item_id>": quantity, ... } }  (an empty object removes the pre-order) */
    public function setFood(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'items' => ['present', 'array'],
            'items.*' => ['integer', 'min:0', 'max:20'],
        ]);
        $this->expireHolds();
        $booking = $this->ownPendingBooking($request, $id);

        DB::transaction(function () use ($booking, $data) {
            $this->writeFoodOrder((int) $booking->booking_id, $data['items']);
            $this->recalc((int) $booking->booking_id);
        });

        return response()->json($this->bundleOf($id));
    }

    /* ------------------------------------------------------ POST /api/bookings/{id}/promo */
    public function applyPromo(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:30']]);
        $this->expireHolds();
        $booking = $this->ownPendingBooking($request, $id);

        $this->recalc((int) $booking->booking_id);
        $fresh = $this->findBooking($id);
        [$promo, $error] = $this->checkPromoCode($data['code'], $id, (float) $fresh->ticket_subtotal + (float) $fresh->food_subtotal);
        if (! $promo) {
            $this->fail($error);
        }
        DB::update('UPDATE booking SET promotion_id = ? WHERE booking_id = ?', [$promo->promotion_id, $id]);
        $this->recalc($id);

        return response()->json(['message' => "{$promo->promo_code} applied."] + $this->bundleOf($id));
    }

    /* ----------------------------------------------------- DELETE /api/bookings/{id}/promo */
    public function removePromo(Request $request, int $id): JsonResponse
    {
        $this->expireHolds();
        $this->ownPendingBooking($request, $id);
        DB::update('UPDATE booking SET promotion_id = NULL WHERE booking_id = ?', [$id]);
        $this->recalc($id);

        return response()->json($this->bundleOf($id));
    }

    /* -------------------------------------------------------- POST /api/bookings/{id}/pay */
    /**
     * Step 3: take the payment and, when it succeeds, confirm the booking and issue one ticket per seat.
     * There is no real payment gateway yet: while APP_DEBUG is on, the client may send outcome=FAILED to test
     * a declined payment. Otherwise the payment is always approved.
     */
    public function pay(Request $request, int $id): JsonResponse
    {
        $me = $request->attributes->get('auth_user');
        $data = $request->validate([
            'method' => ['required', Rule::in(['CARD', 'EASYPAISA', 'JAZZCASH'])], // cash is taken at the counter only
            'outcome' => ['nullable', Rule::in(['SUCCESS', 'FAILED'])],
        ]);
        $this->expireHolds();
        $booking = $this->ownPendingBooking($request, $id);

        $this->recalc($id);
        $this->dropInvalidPromo($booking);

        $ok = (config('app.debug') ? ($data['outcome'] ?? 'SUCCESS') : 'SUCCESS') === 'SUCCESS';
        DB::transaction(function () use ($id, $data, $ok, $me) {
            $fresh = DB::selectOne('SELECT * FROM booking WHERE booking_id = ? FOR UPDATE', [$id]);
            if ($fresh->booking_status !== 'PENDING') {
                $this->fail('This booking can no longer be paid.');
            }
            $this->recordPayment($fresh, $data['method'], $ok, null);
            if ($ok) {
                $this->confirmBooking($fresh, (int) $me->user_id);
            }
        });
        if ($ok) {
            $this->audit($request, $me->user_id, 'CONFIRM', 'booking', $id, ['booking_status' => 'PENDING'], ['booking_status' => 'CONFIRMED']);
        }

        return response()->json(['ok' => $ok, 'message' => $ok ? 'Payment received.' : 'The payment was declined. Please try again or use another method.'] + $this->bundleOf($id));
    }

    /* ------------------------------------------------------ POST /api/bookings/{id}/cancel */
    public function cancel(Request $request, int $id): JsonResponse
    {
        $me = $request->attributes->get('auth_user');
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:200']]);
        $this->expireHolds();
        $booking = $this->authorizedBooking($request, $id);
        $staff = $me->role !== 'CUSTOMER';

        $check = $this->canCancel($booking, $staff);
        if (! $check['ok']) {
            $this->fail($check['reason'], 409);
        }
        $was = $booking->booking_status;

        $refund = DB::transaction(fn () => $this->cancelRows($booking, $staff ? (int) $me->user_id : null));

        $this->audit(
            $request, $me->user_id, 'CANCEL', 'booking', $id,
            ['booking_status' => $was], ['booking_status' => 'CANCELLED', 'refund' => $refund, 'reason' => $data['reason'] ?? null]
        );

        return response()->json(['refund' => $refund] + $this->bundleOf($id));
    }

    /* ------------------------------------------------------------ POST /api/counter/sale */
    /** Box office: hold + food + immediate payment in one step. Everything is saved or nothing is. */
    public function counterSale(Request $request): JsonResponse
    {
        $me = $request->attributes->get('auth_user');
        $data = $request->validate([
            'showtime_id' => ['required', 'integer'],
            'seat_ids' => ['required', 'array', 'min:1', 'max:'.self::MAX_SEATS],
            'seat_ids.*' => ['integer'],
            'guest_phone' => ['required', 'string', 'min:7', 'max:30'],
            'method' => ['required', Rule::in(self::METHODS)],
            'food' => ['nullable', 'array'],
            'food.*' => ['integer', 'min:0', 'max:20'],
        ]);
        $this->expireHolds();

        $cinema = DB::selectOne(
            'SELECT sc.cinema_id FROM showtime s JOIN screen sc ON sc.screen_id = s.screen_id WHERE s.showtime_id = ?',
            [$data['showtime_id']]
        );
        if (! $cinema) {
            $this->fail('Show not found.', 404);
        }
        if (! $this->staffMayAccess($me, (int) $cinema->cinema_id)) {
            $this->fail('You can only sell tickets for your own cinema.', 403);
        }

        $bookingId = DB::transaction(function () use ($data, $me) {
            $id = $this->createHold((int) $data['showtime_id'], $data['seat_ids'], null, trim($data['guest_phone']), 'COUNTER', (int) $me->user_id, true);
            if (! empty($data['food'])) {
                $this->writeFoodOrder($id, $data['food']);
            }
            $this->recalc($id);
            $booking = DB::selectOne('SELECT * FROM booking WHERE booking_id = ?', [$id]);
            $this->recordPayment($booking, $data['method'], true, (int) $me->user_id);
            $this->confirmBooking($booking, (int) $me->user_id);

            return $id;
        });
        $this->audit($request, $me->user_id, 'CONFIRM', 'booking', $bookingId, null, ['channel' => 'COUNTER', 'method' => $data['method']]);

        return response()->json($this->bundleOf($bookingId), 201);
    }

    /* ------------------------------------------------------------------------- steps */

    /** Creates a PENDING booking with HELD seats (inside its own transaction unless one is already open). Returns the booking id. */
    private function createHold(int $showtimeId, array $seatIds, ?int $userId, ?string $guestPhone, string $channel, ?int $soldBy, bool $staff): int
    {
        try {
            return DB::transaction(function () use ($showtimeId, $seatIds, $userId, $guestPhone, $channel, $soldBy, $staff) {
                $show = $this->lockShow($showtimeId);
                if (! $this->isBookable($show, $staff)) {
                    $this->fail('Booking for this show is closed.', 409);
                }
                $seats = $this->checkSeatPick($show, $seatIds, 0);
                $now = Carbon::now();
                $deadline = $this->stamp($now->copy()->addMinutes(self::HOLD_MINUTES));

                DB::insert(
                    "INSERT INTO booking (booking_reference, user_id, guest_phone, showtime_id, booking_channel, sold_by_user_id,
                                          booking_status, booking_time, payment_deadline)
                     VALUES (?, ?, ?, ?, ?, ?, 'PENDING', ?, ?)",
                    [$this->newBookingReference(), $userId, $guestPhone, $showtimeId, $channel, $soldBy, $this->stamp($now), $deadline]
                );
                $id = (int) DB::getPdo()->lastInsertId();
                $this->insertHeldSeats($id, $show, $seats, $deadline);
                $this->recalc($id);

                return $id;
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23000') { // the unique key on (show, seat) caught a clash
                $this->fail('One of the seats was just taken. Please choose other seats.', 409);
            }
            throw $e;
        }
    }

    /** Replaces the food pre-order of a booking. $items = [food_item_id => quantity]. Call inside a transaction. */
    private function writeFoodOrder(int $bookingId, array $items): void
    {
        $items = array_filter(array_map('intval', $items), fn ($q) => $q > 0);
        $order = DB::selectOne("SELECT food_order_id FROM food_order WHERE booking_id = ? AND order_status <> 'CANCELLED' LIMIT 1", [$bookingId]);

        if (! $items) {
            if ($order) {
                DB::delete('DELETE FROM order_detail WHERE food_order_id = ?', [$order->food_order_id]);
                DB::delete('DELETE FROM food_order WHERE food_order_id = ?', [$order->food_order_id]);
            }

            return;
        }

        $ids = array_map('intval', array_keys($items));
        $foods = [];
        foreach (DB::select('SELECT food_item_id, item_name, current_price, stock_quantity, availability_status FROM food_item WHERE food_item_id IN ('.$this->placeholders($ids).')', $ids) as $f) {
            $foods[(int) $f->food_item_id] = $f;
        }
        foreach ($ids as $foodId) {
            if (! isset($foods[$foodId])) {
                $this->fail('One of the food items does not exist.');
            }
            if ($foods[$foodId]->availability_status !== 'AVAILABLE' || (int) $foods[$foodId]->stock_quantity <= 0) {
                $this->fail("{$foods[$foodId]->item_name} is no longer available.");
            }
            if ((int) $foods[$foodId]->stock_quantity < $items[$foodId]) {
                $this->fail("Only {$foods[$foodId]->stock_quantity} left for {$foods[$foodId]->item_name}.");
            }
        }

        if (! $order) {
            DB::insert("INSERT INTO food_order (booking_id, order_time, order_status, total_amount) VALUES (?, ?, 'PLACED', 0)", [$bookingId, $this->stamp()]);
            $orderId = (int) DB::getPdo()->lastInsertId();
        } else {
            $orderId = (int) $order->food_order_id;
            DB::delete('DELETE FROM order_detail WHERE food_order_id = ?', [$orderId]);
        }

        $total = 0.0;
        foreach ($items as $foodId => $quantity) {
            $price = (float) $foods[(int) $foodId]->current_price; // price snapshot
            DB::insert(
                'INSERT INTO order_detail (food_order_id, food_item_id, quantity, unit_price) VALUES (?, ?, ?, ?)',
                [$orderId, $foodId, $quantity, $price]
            );
            $total += $quantity * $price;
        }
        DB::update('UPDATE food_order SET total_amount = ? WHERE food_order_id = ?', [$total, $orderId]);
    }

    /** Writes the payment row (SUCCESS or FAILED) for the booking's current total. Zero totals need no payment. */
    private function recordPayment(object $booking, string $method, bool $ok, ?int $processedBy): void
    {
        $total = (float) DB::selectOne('SELECT total_amount FROM booking WHERE booking_id = ?', [$booking->booking_id])->total_amount;
        if ($total <= 0) {
            return;
        }
        $now = $this->stamp();
        $prefix = $method === 'CASH' ? 'CSH' : 'TXN';
        DB::insert(
            'INSERT INTO payment (booking_id, payment_type, amount, payment_method, payment_status, transaction_reference, processed_by_user_id, created_at, paid_at)
             VALUES (?, \'PAYMENT\', ?, ?, ?, ?, ?, ?, ?)',
            [$booking->booking_id, $total, $method, $ok ? 'SUCCESS' : 'FAILED', $prefix.$this->digits(9), $processedBy, $now, $ok ? $now : null]
        );
    }

    /** PENDING -> CONFIRMED: seats become CONFIRMED and every seat gets its ticket. */
    private function confirmBooking(object $booking, int $actorId): void
    {
        DB::update("UPDATE booking SET booking_status = 'CONFIRMED', payment_deadline = NULL WHERE booking_id = ?", [$booking->booking_id]);
        $held = DB::select("SELECT booking_seat_id FROM booking_seat WHERE booking_id = ? AND seat_status = 'HELD'", [$booking->booking_id]);
        DB::update("UPDATE booking_seat SET seat_status = 'CONFIRMED', hold_expires_at = NULL WHERE booking_id = ? AND seat_status = 'HELD'", [$booking->booking_id]);
        $now = $this->stamp();
        foreach ($held as $seat) {
            do {
                $code = $this->randomCode(16);
            } while (DB::selectOne('SELECT ticket_id FROM ticket WHERE ticket_code = ?', [$code]));
            DB::insert("INSERT INTO ticket (booking_seat_id, ticket_code, ticket_status, issued_at) VALUES (?, ?, 'VALID', ?)", [$seat->booking_seat_id, $code, $now]);
        }
        $foodLines = DB::select(
            "SELECT d.food_item_id, d.quantity
               FROM order_detail d
               JOIN food_order o ON o.food_order_id = d.food_order_id
              WHERE o.booking_id = ? AND o.order_status <> 'CANCELLED'
              ORDER BY d.order_detail_id",
            [$booking->booking_id]
        );
        foreach ($foodLines as $line) {
            $item = DB::selectOne(
                'SELECT food_item_id, item_name, stock_quantity, availability_status FROM food_item WHERE food_item_id = ? FOR UPDATE',
                [$line->food_item_id]
            );
            if (! $item || $item->availability_status !== 'AVAILABLE' || (int) $item->stock_quantity < (int) $line->quantity) {
                $name = $item ? $item->item_name : 'One of the food items';
                $this->fail("{$name} no longer has enough stock available.", 409);
            }
            $newStock = max(0, (int) $item->stock_quantity - (int) $line->quantity);
            $newStatus = $newStock === 0 ? 'UNAVAILABLE' : 'AVAILABLE';
            DB::update(
                'UPDATE food_item SET stock_quantity = ?, availability_status = ? WHERE food_item_id = ?',
                [$newStock, $newStatus, $line->food_item_id]
            );
        }
        DB::update("UPDATE food_order SET order_status = 'PLACED' WHERE booking_id = ? AND order_status <> 'CANCELLED'", [$booking->booking_id]);
    }

    /** @return array{ok: bool, reason?: string} */
    private function canCancel(object $booking, bool $staff): array
    {
        if ($booking->booking_status === 'PENDING') {
            return ['ok' => true];
        }
        if ($booking->booking_status !== 'CONFIRMED') {
            return ['ok' => false, 'reason' => 'This booking is not active.'];
        }
        $used = DB::selectOne(
            "SELECT COUNT(*) AS n FROM ticket t JOIN booking_seat bs ON bs.booking_seat_id = t.booking_seat_id
              WHERE bs.booking_id = ? AND t.ticket_status = 'USED'",
            [$booking->booking_id]
        )->n;
        if ((int) $used > 0) {
            return ['ok' => false, 'reason' => 'Tickets have already been used.'];
        }
        if (! $staff && Carbon::now()->gt(Carbon::parse($booking->start_time)->subHours(self::CANCEL_CUTOFF_HOURS))) {
            return ['ok' => false, 'reason' => 'Free cancellation closes '.self::CANCEL_CUTOFF_HOURS.' hours before the show.'];
        }
        if ($staff && Carbon::now()->gt(Carbon::parse($booking->end_time))) {
            return ['ok' => false, 'reason' => 'The show has already finished.'];
        }

        return ['ok' => true];
    }

    /** If the promo on the booking stopped being valid, remove it and tell the customer (the total changed). */
    private function dropInvalidPromo(object $booking): void
    {
        if (! $booking->promotion_id) {
            return;
        }
        $fresh = $this->findBooking((int) $booking->booking_id);
        $promo = DB::selectOne('SELECT promo_code FROM promotion WHERE promotion_id = ?', [$booking->promotion_id]);
        [$ok, $error] = $this->checkPromoCode($promo->promo_code, (int) $booking->booking_id, (float) $fresh->ticket_subtotal + (float) $fresh->food_subtotal);
        if (! $ok) {
            DB::update('UPDATE booking SET promotion_id = NULL WHERE booking_id = ?', [$booking->booking_id]);
            $this->recalc((int) $booking->booking_id);
            $this->fail("$error The code was removed and your total has changed. Please review it and pay again.", 409);
        }
    }

    /* ------------------------------------------------------------------------- helpers */

    /** Locks the show (and its screen's cinema) so two requests cannot grab the same seat at the same moment. */
    private function lockShow(int $showtimeId): object
    {
        $show = DB::selectOne(
            'SELECT s.showtime_id, s.screen_id, s.start_time, s.end_time, s.show_status, s.base_price, sc.cinema_id
               FROM showtime s JOIN screen sc ON sc.screen_id = s.screen_id
              WHERE s.showtime_id = ? FOR UPDATE',
            [$showtimeId]
        );
        if (! $show) {
            $this->fail('Show not found.', 404);
        }

        return $show;
    }

    /** A booking the signed-in user may see: the customer who owns it, or staff of its cinema. */
    private function authorizedBooking(Request $request, int $id): object
    {
        $me = $request->attributes->get('auth_user');
        $booking = $this->findBooking($id);
        if (! $booking) {
            $this->fail('Booking not found.', 404);
        }
        $owner = $me->role === 'CUSTOMER' && (int) $booking->user_id === (int) $me->user_id;
        if (! $owner && ! $this->staffMayAccess($me, (int) $booking->cinema_id)) {
            $this->fail('Booking not found.', 404); // do not reveal other people's bookings
        }

        return $booking;
    }

    /** The customer's own booking, which must still be waiting for payment. */
    private function ownPendingBooking(Request $request, int $id): object
    {
        $me = $request->attributes->get('auth_user');
        $booking = $this->findBooking($id);
        if (! $booking || (int) $booking->user_id !== (int) $me->user_id) {
            $this->fail('Booking not found.', 404);
        }
        if ($booking->booking_status !== 'PENDING') {
            $this->fail($booking->booking_status === 'EXPIRED' ? 'Your seat hold has expired. Please select your seats again.' : 'This booking can no longer be changed.', 409);
        }

        return $booking;
    }
}
