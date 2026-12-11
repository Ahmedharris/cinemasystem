<?php

namespace Tests\Feature;

use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Module 7 (payments and refunds ledger). Needs the seeded data (php artisan db:seed).
 */
class PaymentModuleTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    private function login(string $email, string $password = 'demo1234'): string
    {
        $this->flushHeaders();

        return $this->postJson('/api/auth/login', ['email' => $email, 'password' => $password])->assertOk()->json('token');
    }

    private function as(string $token): static
    {
        return $this->flushHeaders()->withHeader('Authorization', 'Bearer '.$token);
    }

    /** A customer books 2 seats of a Lahore show and pays: returns [customerToken, bookingId, total]. */
    private function paidBooking(string $outcome = 'SUCCESS'): array
    {
        $this->flushHeaders();
        $reg = $this->postJson('/api/auth/register', ['full_name' => 'Ledger Tester', 'email' => 'ledger'.bin2hex(random_bytes(3)).'@example.com', 'password' => 'secret1'])->assertCreated();
        $token = $reg->json('token');
        $show = DB::selectOne(
            "SELECT s.showtime_id, s.screen_id FROM showtime s JOIN screen sc ON sc.screen_id = s.screen_id
              WHERE s.show_status = 'ON_SALE' AND sc.cinema_id = 1 AND s.start_time > ? ORDER BY s.start_time DESC LIMIT 1",
            [Carbon::now()->addDays(3)->format('Y-m-d H:i:s')]
        );
        $this->assertNotNull($show);
        $seats = array_map(fn ($r) => (int) $r->seat_id, DB::select("SELECT seat_id FROM seat WHERE screen_id = ? AND seat_status = 'ACTIVE' ORDER BY seat_id LIMIT 2", [$show->screen_id]));
        $id = $this->as($token)->postJson('/api/bookings', ['showtime_id' => $show->showtime_id, 'seat_ids' => $seats])->assertCreated()->json('booking.booking_id');
        $res = $this->as($token)->postJson("/api/bookings/$id/pay", ['method' => 'CARD', 'outcome' => $outcome])->assertOk();

        return [$token, $id, (float) $res->json('booking.total_amount')];
    }

    private function ledger(string $token, string $query = ''): array
    {
        return $this->as($token)->getJson('/api/payments'.$query)->assertOk()->json();
    }

    public function test_only_admin_and_manager_can_read_the_ledger(): void
    {
        $this->as($this->login('admin@qissa.pk'))->getJson('/api/payments')->assertOk();
        $this->as($this->login('manager.lahore@qissa.pk'))->getJson('/api/payments')->assertOk();
        $this->as($this->login('boxoffice.lahore@qissa.pk'))->getJson('/api/payments')->assertStatus(403);
        $this->flushHeaders()->getJson('/api/payments')->assertStatus(401);
        [$customer] = $this->paidBooking();
        $this->as($customer)->getJson('/api/payments')->assertStatus(403);
    }

    public function test_totals_follow_payments_failed_attempts_and_refunds(): void
    {
        $admin = $this->login('admin@qissa.pk');
        $before = $this->ledger($admin)['summary'];

        // a declined attempt followed by a successful payment
        [$customer, $id, $total] = $this->paidBooking('FAILED');
        $this->as($customer)->postJson("/api/bookings/$id/pay", ['method' => 'EASYPAISA', 'outcome' => 'SUCCESS'])->assertOk()->assertJsonPath('ok', true);

        $after = $this->ledger($admin);
        $this->assertEqualsWithDelta($before['gross'] + $total, $after['summary']['gross'], 0.01);
        $this->assertSame($before['count'] + 1, $after['summary']['count']);
        $this->assertSame($before['failed'] + 1, $after['summary']['failed']);
        $this->assertEqualsWithDelta($before['refunds'], $after['summary']['refunds'], 0.01);

        // the ledger rows carry the booking reference and the customer
        $rows = collect($after['payments'])->where('booking_id', $id);
        $this->assertCount(2, $rows);
        $this->assertSame('Ledger Tester', $rows->first()['customer_name']);
        $this->assertSame(10, strlen($rows->first()['booking_reference']));
        $this->assertSame(['FAILED', 'SUCCESS'], $rows->pluck('payment_status')->sort()->values()->all());

        // cancelling refunds the money: the net goes back
        $this->as($customer)->postJson("/api/bookings/$id/cancel")->assertOk();
        $final = $this->ledger($admin);
        $this->assertEqualsWithDelta($before['refunds'] + $total, $final['summary']['refunds'], 0.01);
        $this->assertEqualsWithDelta($before['net'], $final['summary']['net'], 0.01);
        $refund = collect($final['payments'])->where('booking_id', $id)->firstWhere('payment_type', 'REFUND');
        $this->assertEqualsWithDelta($total, $refund['amount'], 0.01);
        $this->assertSame('EASYPAISA', $refund['payment_method']); // back to the original method
    }

    public function test_split_by_method_and_period_filter(): void
    {
        $admin = $this->login('admin@qissa.pk');
        [, , $total] = $this->paidBooking();

        $split = collect($this->ledger($admin)['by_method'])->keyBy('payment_method');
        $this->assertTrue($split->has('CARD'));
        $this->assertGreaterThanOrEqual($total, $split['CARD']['amount']);

        $this->assertSame(7, $this->ledger($admin, '?days=7')['days']);
        $this->assertSame(365, $this->ledger($admin, '?days=9999')['days']); // capped
        // a payment made a month ago is outside a 7 day window
        // (the seeded sales history fills the list, so the totals are compared instead of looking for the row)
        $week = $this->ledger($admin, '?days=7')['summary'];
        $twoMonths = $this->ledger($admin, '?days=60')['summary'];
        DB::update("UPDATE payment SET created_at = ? WHERE payment_id = (SELECT m FROM (SELECT MAX(payment_id) AS m FROM payment) x)", [Carbon::now()->subDays(30)->format('Y-m-d H:i:s')]);
        $this->assertSame($week['count'] - 1, $this->ledger($admin, '?days=7')['summary']['count']);
        $this->assertSame($twoMonths['count'], $this->ledger($admin, '?days=60')['summary']['count']);
    }

    public function test_a_manager_only_sees_their_own_cinema(): void
    {
        [, $id] = $this->paidBooking(); // cinema 1 (Lahore)
        $lahore = $this->ledger($this->login('manager.lahore@qissa.pk'));
        $karachi = $this->ledger($this->login('manager.karachi@qissa.pk'));

        $this->assertTrue(collect($lahore['payments'])->contains('booking_id', $id));
        $this->assertFalse(collect($karachi['payments'])->contains('booking_id', $id));
        $this->assertSame([1], collect($lahore['payments'])->pluck('cinema_id')->unique()->values()->all());
        foreach ($karachi['payments'] as $p) {
            $this->assertSame(2, $p['cinema_id']);
        }
        // the two branches together never exceed the whole chain
        $this->assertLessThanOrEqual($this->ledger($this->login('admin@qissa.pk'))['summary']['gross'] + 0.005, $lahore['summary']['gross'] + $karachi['summary']['gross']);
    }
}
