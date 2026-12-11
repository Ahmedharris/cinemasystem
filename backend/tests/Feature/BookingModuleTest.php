<?php

namespace Tests\Feature;

use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Module 6 (bookings, tickets, counter sales). Needs the seeded data (php artisan db:seed).
 * DatabaseTransactions rolls back everything a test writes.
 */
class BookingModuleTest extends TestCase
{
    use DatabaseTransactions;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    /** Registers a fresh customer and returns [token, user_id]. */
    private function newCustomer(): array
    {
        $email = 'booker'.(++$this->n).'.'.bin2hex(random_bytes(3)).'@example.com';
        $this->flushHeaders();
        $res = $this->postJson('/api/auth/register', ['full_name' => 'Test Booker', 'email' => $email, 'password' => 'secret1'])->assertCreated();

        return [$res->json('token'), $res->json('user.user_id')];
    }

    private function bearer(string $token): static
    {
        return $this->flushHeaders()->withHeader('Authorization', 'Bearer '.$token);
    }

    private function staff(string $email = 'boxoffice.lahore@qissa.pk'): static
    {
        $this->flushHeaders();
        $token = $this->postJson('/api/auth/login', ['email' => $email, 'password' => 'demo1234'])->assertOk()->json('token');

        return $this->bearer($token);
    }

    /** An ON_SALE show a few days ahead on a Lahore screen (cinema 1). */
    private function futureShow(): object
    {
        return DB::selectOne(
            "SELECT s.* FROM showtime s JOIN screen sc ON sc.screen_id = s.screen_id
              WHERE s.show_status = 'ON_SALE' AND sc.cinema_id = 1 AND s.start_time > ? AND s.start_time < ?
              ORDER BY s.start_time LIMIT 1",
            [Carbon::now()->addDay()->format('Y-m-d H:i:s'), Carbon::now()->addDays(4)->format('Y-m-d H:i:s')]
        );
    }

    /** @return int[] */
    private function seats(object $show, int $count, int $offset = 0): array
    {
        return array_map(fn ($r) => (int) $r->seat_id, DB::select(
            "SELECT seat_id FROM seat WHERE screen_id = ? AND seat_status = 'ACTIVE' ORDER BY seat_id LIMIT $count OFFSET $offset",
            [$show->screen_id]
        ));
    }

    private function hold(string $token, object $show, array $seatIds)
    {
        return $this->bearer($token)->postJson('/api/bookings', ['showtime_id' => $show->showtime_id, 'seat_ids' => $seatIds]);
    }

    /** Move a show to "started 5 minutes ago" (today), so check-in and counter rules can be exercised. */
    private function startShowNow(object $show): void
    {
        $start = Carbon::now()->subMinutes(5);
        if ($start->format('Y-m-d') !== Carbon::now()->format('Y-m-d')) {
            $start = Carbon::now()->addMinutes(10);
        }
        DB::update(
            'UPDATE showtime SET start_time = ?, end_time = ? WHERE showtime_id = ?',
            [$start->format('Y-m-d H:i:s'), $start->copy()->addHours(2)->format('Y-m-d H:i:s'), $show->showtime_id]
        );
    }

    public function test_holding_seats_prices_them_and_blocks_other_customers(): void
    {
        $show = $this->futureShow();
        [$a] = $this->newCustomer();
        [$b] = $this->newCustomer();
        $seats = $this->seats($show, 2);

        $res = $this->hold($a, $show, $seats)->assertCreated();
        $booking = $res->json('booking');
        $this->assertSame('PENDING', $booking['booking_status']);
        $this->assertSame(10, strlen($booking['booking_reference']));
        $this->assertCount(2, $res->json('booking_seats'));
        $expected = array_sum(array_map(fn ($s) => (float) $s->price, DB::select(
            'SELECT p.price FROM booking_seat bs JOIN seat se ON se.seat_id = bs.seat_id
               JOIN showtime_price p ON p.showtime_id = bs.showtime_id AND p.seat_category_id = se.seat_category_id
              WHERE bs.booking_id = ?',
            [$booking['booking_id']]
        )));
        $this->assertEquals($expected, (float) $booking['total_amount']);

        // the booking comes with the show it belongs to, and the timetable counts the held seats
        $this->assertSame($show->showtime_id, $res->json('showtimes.0.showtime_id'));
        $this->assertNotEmpty($res->json('showtime_prices'));
        $listed = collect($this->getJson('/api/showtimes')->assertOk()->json('showtimes'))->firstWhere('showtime_id', $show->showtime_id);
        $this->assertSame(2, $listed['taken_seats']);

        $this->assertEqualsCanonicalizing($seats, $this->getJson("/api/showtimes/{$show->showtime_id}/taken-seats")->json('taken'));
        $this->hold($b, $show, [$seats[0]])->assertStatus(409);          // already held by someone else
        $this->hold($b, $show, $this->seats($show, 1, 5))->assertCreated(); // other seats are free
    }

    public function test_holds_expire_and_free_the_seats(): void
    {
        $show = $this->futureShow();
        [$a] = $this->newCustomer();
        [$b] = $this->newCustomer();
        $seats = $this->seats($show, 1, 10);

        $id = $this->hold($a, $show, $seats)->assertCreated()->json('booking.booking_id');
        DB::update('UPDATE booking SET payment_deadline = ? WHERE booking_id = ?', [Carbon::now()->subMinute()->format('Y-m-d H:i:s'), $id]);

        $this->assertSame([], $this->getJson("/api/showtimes/{$show->showtime_id}/taken-seats")->json('taken'));
        $this->assertSame('EXPIRED', DB::selectOne('SELECT booking_status s FROM booking WHERE booking_id = ?', [$id])->s);
        $this->bearer($a)->postJson("/api/bookings/$id/pay", ['method' => 'CARD'])->assertStatus(409);
        $this->hold($b, $show, $seats)->assertCreated(); // somebody else can take the seat now
    }

    public function test_pick_validation(): void
    {
        $show = $this->futureShow();
        [$a] = $this->newCustomer();
        $this->hold($a, $show, [])->assertStatus(422);
        $this->hold($a, $show, $this->seats($show, 9))->assertStatus(422); // max 8
        $foreign = (int) DB::selectOne('SELECT seat_id FROM seat WHERE screen_id <> ? LIMIT 1', [$show->screen_id])->seat_id;
        $this->hold($a, $show, [$foreign])->assertStatus(422);
        $broken = $this->seats($show, 1, 20)[0];
        DB::update("UPDATE seat SET seat_status = 'BROKEN' WHERE seat_id = ?", [$broken]);
        $this->hold($a, $show, [$broken])->assertStatus(422);
        $this->flushHeaders()->postJson('/api/bookings', ['showtime_id' => $show->showtime_id, 'seat_ids' => [1]])->assertStatus(401);
    }

    public function test_full_checkout_with_food_promo_payment_and_tickets(): void
    {
        $show = $this->futureShow();
        [$a, $userId] = $this->newCustomer();
        $seats = $this->seats($show, 3, 30);
        $id = $this->hold($a, $show, $seats)->assertCreated()->json('booking.booking_id');

        // food: 2 x popcorn (650) + 1 x drink (250); item 10 is unavailable
        $this->bearer($a)->putJson("/api/bookings/$id/food", ['items' => [10 => 1]])->assertStatus(422);
        $res = $this->bearer($a)->putJson("/api/bookings/$id/food", ['items' => [1 => 2, 7 => 1]])->assertOk();
        $this->assertEquals(1550.0, (float) $res->json('booking.food_subtotal'));
        $this->assertCount(2, $res->json('order_details'));

        // promo WELCOME10: 10% up to Rs. 500, minimum order 1000
        $this->bearer($a)->postJson("/api/bookings/$id/promo", ['code' => 'nope'])->assertStatus(422);
        $res = $this->bearer($a)->postJson("/api/bookings/$id/promo", ['code' => 'welcome10'])->assertOk();
        $gross = (float) $res->json('booking.ticket_subtotal') + (float) $res->json('booking.food_subtotal');
        $this->assertEquals(min(round($gross * 0.10), 500), (float) $res->json('booking.discount_amount'));
        $total = (float) $res->json('booking.total_amount');
        $this->assertEquals($gross - (float) $res->json('booking.discount_amount'), $total);
        $this->bearer($a)->postJson("/api/bookings/$id/promo", ['code' => 'EIDSPECIAL'])->assertStatus(422); // expired
        $this->bearer($a)->deleteJson("/api/bookings/$id/promo")->assertOk()->assertJsonPath('booking.discount_amount', '0.00');
        $this->bearer($a)->postJson("/api/bookings/$id/promo", ['code' => 'WELCOME10'])->assertOk();

        // cash is for the counter only; a declined card keeps the hold
        $this->bearer($a)->postJson("/api/bookings/$id/pay", ['method' => 'CASH'])->assertStatus(422);
        $declined = $this->bearer($a)->postJson("/api/bookings/$id/pay", ['method' => 'CARD', 'outcome' => 'FAILED'])->assertOk();
        $this->assertFalse($declined->json('ok'));
        $this->assertSame('PENDING', $declined->json('booking.booking_status'));
        $this->assertSame([], $declined->json('tickets'));

        $paid = $this->bearer($a)->postJson("/api/bookings/$id/pay", ['method' => 'CARD'])->assertOk();
        $this->assertTrue($paid->json('ok'));
        $this->assertSame('CONFIRMED', $paid->json('booking.booking_status'));
        $this->assertNull($paid->json('booking.payment_deadline'));
        $this->assertCount(3, $paid->json('tickets'));
        $this->assertCount(3, array_unique(array_column($paid->json('tickets'), 'ticket_code')));
        $this->assertSame(16, strlen($paid->json('tickets.0.ticket_code')));
        $statuses = array_column($paid->json('payments'), 'payment_status');
        $this->assertSame(['FAILED', 'SUCCESS'], $statuses);
        $this->assertEquals($total, (float) $paid->json('payments.1.amount'));
        $this->assertSame(['CONFIRMED', 'CONFIRMED', 'CONFIRMED'], array_column($paid->json('booking_seats'), 'seat_status'));

        // it shows up in "my bookings" and nobody else can open it
        $this->assertCount(1, $this->bearer($a)->getJson('/api/bookings/mine')->assertOk()->json('bookings'));
        [$other] = $this->newCustomer();
        $this->bearer($other)->getJson("/api/bookings/$id")->assertStatus(404);
        $this->bearer($other)->postJson("/api/bookings/$id/cancel")->assertStatus(404);
        $this->assertSame($userId, (int) $this->bearer($a)->getJson("/api/bookings/$id")->json('booking.user_id'));
    }

    public function test_cancelling_refunds_frees_seats_and_respects_the_cutoff(): void
    {
        $show = $this->futureShow();
        [$a] = $this->newCustomer();
        $seats = $this->seats($show, 2, 40);
        $id = $this->hold($a, $show, $seats)->json('booking.booking_id');
        $this->bearer($a)->postJson("/api/bookings/$id/pay", ['method' => 'EASYPAISA'])->assertOk();
        $paid = (float) DB::selectOne("SELECT amount FROM payment WHERE booking_id = ? AND payment_type = 'PAYMENT'", [$id])->amount;

        $res = $this->bearer($a)->postJson("/api/bookings/$id/cancel", ['reason' => 'Plans changed'])->assertOk();
        $this->assertEquals($paid, (float) $res->json('refund'));
        $this->assertSame('CANCELLED', $res->json('booking.booking_status'));
        $refund = DB::selectOne("SELECT amount, payment_status, payment_method FROM payment WHERE booking_id = ? AND payment_type = 'REFUND'", [$id]);
        $this->assertEquals($paid, (float) $refund->amount);
        $this->assertSame('EASYPAISA', $refund->payment_method);
        $this->assertSame([], $this->getJson("/api/showtimes/{$show->showtime_id}/taken-seats")->json('taken'));
        $this->assertSame(0, (int) DB::selectOne("SELECT COUNT(*) n FROM ticket t JOIN booking_seat bs ON bs.booking_seat_id = t.booking_seat_id WHERE bs.booking_id = ? AND t.ticket_status = 'VALID'", [$id])->n);
        $this->bearer($a)->postJson("/api/bookings/$id/cancel")->assertStatus(409); // already cancelled

        // inside the 2-hour window a customer can no longer cancel, staff still can
        $id2 = $this->hold($a, $show, $this->seats($show, 1, 50))->json('booking.booking_id');
        $this->bearer($a)->postJson("/api/bookings/$id2/pay", ['method' => 'CARD'])->assertOk();
        DB::update('UPDATE showtime SET start_time = ?, end_time = ? WHERE showtime_id = ?', [
            Carbon::now()->addHour()->addSeconds(37)->format('Y-m-d H:i:s'), Carbon::now()->addHours(3)->format('Y-m-d H:i:s'), $show->showtime_id,
        ]);
        $this->bearer($a)->postJson("/api/bookings/$id2/cancel")->assertStatus(409);
        $this->staff()->postJson("/api/bookings/$id2/cancel")->assertOk()->assertJsonPath('booking.booking_status', 'CANCELLED');
    }

    public function test_counter_sale_then_check_in(): void
    {
        $show = $this->futureShow();
        $this->startShowNow($show);
        $seats = $this->seats($show, 2, 60);

        $res = $this->staff()->postJson('/api/counter/sale', [
            'showtime_id' => $show->showtime_id, 'seat_ids' => $seats, 'guest_phone' => '0300-1234567', 'method' => 'CASH', 'food' => [7 => 2],
        ])->assertCreated();
        $this->assertSame('COUNTER', $res->json('booking.booking_channel'));
        $this->assertSame('CONFIRMED', $res->json('booking.booking_status'));
        $this->assertNull($res->json('booking.user_id'));
        $this->assertSame('SUCCESS', $res->json('payments.0.payment_status'));
        $this->assertSame('CASH', $res->json('payments.0.payment_method'));
        $this->assertCount(2, $res->json('tickets'));
        $code = $res->json('tickets.0.ticket_code');

        $this->staff()->getJson("/api/tickets/$code")->assertOk()->assertJsonPath('ticket.ticket_status', 'VALID');
        $in = $this->staff()->postJson('/api/tickets/check-in', ['code' => strtolower($code)])->assertOk();
        $this->assertSame('USED', $in->json('ticket.ticket_status'));
        $this->staff()->postJson('/api/tickets/check-in', ['code' => $code])->assertStatus(409); // already used
        $this->staff()->postJson('/api/tickets/check-in', ['code' => 'NOSUCHTICKET0000'])->assertStatus(404);
        // a used ticket blocks cancelling the booking
        $this->staff('admin@qissa.pk')->postJson('/api/bookings/'.$res->json('booking.booking_id').'/cancel')->assertStatus(409);
    }

    public function test_counter_rules_and_branch_limits(): void
    {
        $show = $this->futureShow(); // cinema 1
        $seats = $this->seats($show, 1, 70);
        $body = ['showtime_id' => $show->showtime_id, 'seat_ids' => $seats, 'guest_phone' => '0300-7654321', 'method' => 'CARD'];

        $this->staff('manager.karachi@qissa.pk')->postJson('/api/counter/sale', $body)->assertStatus(403); // other cinema
        $this->staff()->postJson('/api/counter/sale', array_merge($body, ['guest_phone' => '12']))->assertStatus(422);
        [$customer] = $this->newCustomer();
        $this->bearer($customer)->postJson('/api/counter/sale', $body)->assertStatus(403);
        $this->staff()->postJson('/api/counter/sale', $body)->assertCreated();
        $this->staff()->postJson('/api/counter/sale', $body)->assertStatus(409); // seat already sold

        // staff list is limited to the own cinema; the Karachi manager does not see this sale
        $mine = $this->staff()->getJson('/api/bookings')->assertOk()->json('bookings');
        $this->assertNotEmpty($mine);
        foreach ($this->staff('manager.karachi@qissa.pk')->getJson('/api/bookings')->json('bookings') as $b) {
            $cinema = DB::selectOne('SELECT sc.cinema_id c FROM showtime s JOIN screen sc ON sc.screen_id = s.screen_id WHERE s.showtime_id = ?', [$b['showtime_id']])->c;
            $this->assertSame(2, (int) $cinema);
        }
    }

    public function test_cancelling_a_show_refunds_its_bookings(): void
    {
        $show = $this->futureShow();
        [$a] = $this->newCustomer();
        $id = $this->hold($a, $show, $this->seats($show, 1, 80))->json('booking.booking_id');
        $this->bearer($a)->postJson("/api/bookings/$id/pay", ['method' => 'JAZZCASH'])->assertOk();

        $this->staff('admin@qissa.pk')->postJson("/api/showtimes/{$show->showtime_id}/cancel")->assertOk()->assertJsonPath('bookings_refunded', 1);
        $this->assertSame('CANCELLED', DB::selectOne('SELECT booking_status s FROM booking WHERE booking_id = ?', [$id])->s);
        $this->assertSame(1, (int) DB::selectOne("SELECT COUNT(*) n FROM payment WHERE booking_id = ? AND payment_type = 'REFUND'", [$id])->n);
    }

    public function test_the_database_itself_refuses_a_double_booking(): void
    {
        $show = $this->futureShow();
        [$a] = $this->newCustomer();
        $seat = $this->seats($show, 1, 90)[0];
        $id = $this->hold($a, $show, [$seat])->json('booking.booking_id');

        $this->expectException(QueryException::class);
        DB::insert(
            "INSERT INTO booking_seat (booking_id, showtime_id, screen_id, seat_id, seat_price, seat_status) VALUES (?, ?, ?, ?, 100, 'CONFIRMED')",
            [$id, $show->showtime_id, $show->screen_id, $seat]
        );
    }
}
