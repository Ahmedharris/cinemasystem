<?php

namespace Tests\Feature;

use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Module 9 (dashboard and reports). Needs the seeded data (php artisan db:seed), including the sales history.
 * The history is random, so the tests compare figures before and after a booking made inside the test.
 */
class ReportModuleTest extends TestCase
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

    /** A customer books and pays 2 seats of a Lahore show: returns [customerToken, bookingId, total]. */
    private function paidBooking(): array
    {
        $this->flushHeaders();
        $reg = $this->postJson('/api/auth/register', ['full_name' => 'Report Tester', 'email' => 'report'.bin2hex(random_bytes(3)).'@example.com', 'password' => 'secret1'])->assertCreated();
        $token = $reg->json('token');
        $show = DB::selectOne(
            "SELECT s.showtime_id, s.screen_id FROM showtime s JOIN screen sc ON sc.screen_id = s.screen_id
              WHERE s.show_status = 'ON_SALE' AND sc.cinema_id = 1 AND s.start_time > ? ORDER BY s.start_time DESC LIMIT 1",
            [Carbon::now()->addDays(3)->format('Y-m-d H:i:s')]
        );
        $this->assertNotNull($show);
        $seats = array_map(fn ($r) => (int) $r->seat_id, DB::select("SELECT seat_id FROM seat WHERE screen_id = ? AND seat_status = 'ACTIVE' ORDER BY seat_id LIMIT 2", [$show->screen_id]));
        $id = $this->as($token)->postJson('/api/bookings', ['showtime_id' => $show->showtime_id, 'seat_ids' => $seats])->assertCreated()->json('booking.booking_id');
        $res = $this->as($token)->postJson("/api/bookings/$id/pay", ['method' => 'CARD'])->assertOk();

        return [$token, $id, (float) $res->json('booking.total_amount')];
    }

    private function summary(string $token, string $query = '?days=7'): array
    {
        return $this->as($token)->getJson('/api/reports/summary'.$query)->assertOk()->json();
    }

    private function dashboard(string $token): array
    {
        return $this->as($token)->getJson('/api/reports/dashboard')->assertOk()->json();
    }

    public function test_who_may_read_which_report(): void
    {
        $this->as($this->login('admin@qissa.pk'))->getJson('/api/reports/summary')->assertOk();
        $this->as($this->login('manager.lahore@qissa.pk'))->getJson('/api/reports/summary')->assertOk();
        $box = $this->login('boxoffice.lahore@qissa.pk');
        $this->as($box)->getJson('/api/reports/dashboard')->assertOk();
        $this->as($box)->getJson('/api/reports/summary')->assertStatus(403);
        $this->flushHeaders()->getJson('/api/reports/dashboard')->assertStatus(401);
        [$customer] = $this->paidBooking();
        $this->as($customer)->getJson('/api/reports/dashboard')->assertStatus(403);
        $this->as($customer)->getJson('/api/reports/summary')->assertStatus(403);
    }

    public function test_dashboard_shape_for_admin_and_for_a_manager(): void
    {
        $admin = $this->dashboard($this->login('admin@qissa.pk'));
        $this->assertCount(7, $admin['revenue_by_day']);
        $this->assertSame(Carbon::today()->format('Y-m-d'), $admin['revenue_by_day'][6]['date']);
        $this->assertIsArray($admin['revenue_by_cinema']); // only administrators see the cinemas side by side
        $this->assertGreaterThanOrEqual(2, count($admin['revenue_by_cinema']));
        $this->assertNull($admin['food_sales']);
        $this->assertLessThanOrEqual(5, count($admin['top_movies']));
        $this->assertLessThanOrEqual(7, count($admin['recent_bookings']));
        $this->assertGreaterThanOrEqual(0, $admin['avg_occupancy_48h']);
        $this->assertLessThanOrEqual(100, $admin['avg_occupancy_48h']);
        foreach ($admin['todays_shows'] as $show) {
            $this->assertSame(Carbon::today()->format('Y-m-d'), substr($show['start_time'], 0, 10));
            $this->assertLessThanOrEqual($show['capacity'], $show['taken']);
        }

        $manager = $this->dashboard($this->login('manager.lahore@qissa.pk'));
        $this->assertNull($manager['revenue_by_cinema']);
        $this->assertIsArray($manager['food_sales']);
        foreach ($manager['todays_shows'] as $show) {
            $this->assertSame(1, $show['cinema_id']);
        }
    }

    public function test_figures_follow_a_new_booking_and_its_cancellation(): void
    {
        $admin = $this->login('admin@qissa.pk');
        $before = $this->summary($admin);
        $beforeDash = $this->dashboard($admin);

        [$customer, $id, $total] = $this->paidBooking();
        $after = $this->summary($admin);

        $this->assertEqualsWithDelta($before['payments']['gross'] + $total, $after['payments']['gross'], 0.01);
        $this->assertSame($before['payments']['count'] + 1, $after['payments']['count']);
        $this->assertSame($before['tickets_sold'] + 2, $after['tickets_sold']);
        $this->assertSame(array_sum(array_column($before['tickets_by_movie'], 'value')) + 2, array_sum(array_column($after['tickets_by_movie'], 'value')));
        $this->assertSame($after['tickets_sold'], array_sum(array_column($after['tickets_by_movie'], 'value')));

        $card = fn (array $r) => collect($r['payment_split'])->firstWhere('label', 'CARD')['value'] ?? 0;
        $this->assertEqualsWithDelta($card($before) + $total, $card($after), 0.01);

        $today = fn (array $r) => collect($r['revenue_by_day'])->firstWhere('date', Carbon::today()->format('Y-m-d'));
        $this->assertEqualsWithDelta($today($before)['value'] + $total, $today($after)['value'], 0.01);
        $this->assertSame($today($before)['tickets'] + 2, $today($after)['tickets']);

        $dash = $this->dashboard($admin);
        $this->assertSame($beforeDash['upcoming_bookings'] + 1, $dash['upcoming_bookings']);
        $this->assertSame($id, $dash['recent_bookings'][0]['booking_id']);

        // cancelling refunds the money and takes the tickets out of the sales
        $this->as($customer)->postJson("/api/bookings/$id/cancel")->assertOk();
        $final = $this->summary($admin);
        $this->assertEqualsWithDelta($before['payments']['net'], $final['payments']['net'], 0.01);
        $this->assertEqualsWithDelta($before['payments']['refunds'] + $total, $final['payments']['refunds'], 0.01);
        $this->assertSame($before['tickets_sold'], $final['tickets_sold']);
        $this->assertSame($beforeDash['upcoming_bookings'], $this->dashboard($admin)['upcoming_bookings']);
    }

    public function test_a_manager_only_sees_their_own_cinema(): void
    {
        $lahore = $this->login('manager.lahore@qissa.pk');
        $karachi = $this->login('manager.karachi@qissa.pk');
        $beforeL = $this->summary($lahore);
        $beforeK = $this->summary($karachi);

        [, , $total] = $this->paidBooking(); // a Lahore show

        $afterL = $this->summary($lahore);
        $afterK = $this->summary($karachi);
        $this->assertEqualsWithDelta($beforeL['payments']['gross'] + $total, $afterL['payments']['gross'], 0.01);
        $this->assertSame($beforeL['tickets_sold'] + 2, $afterL['tickets_sold']);
        $this->assertEqualsWithDelta($beforeK['payments']['gross'], $afterK['payments']['gross'], 0.01);
        $this->assertSame($beforeK['tickets_sold'], $afterK['tickets_sold']);
        $this->assertNull($afterL['revenue_by_cinema']);

        // every cinema's net adds up to the chain's net
        $admin = $this->summary($this->login('admin@qissa.pk'), '?days=0');
        $this->assertEqualsWithDelta($admin['payments']['net'], array_sum(array_column($admin['revenue_by_cinema'], 'value')), 0.01);
    }

    public function test_period_filter(): void
    {
        $admin = $this->login('admin@qissa.pk');
        $this->assertSame(7, $this->summary($admin, '?days=7')['days']);
        $this->assertSame(3650, $this->summary($admin, '?days=999999')['days']); // capped
        $this->assertSame(1, count($this->summary($admin, '?days=1')['revenue_by_day']));
        $this->assertSame(30, count($this->summary($admin, '?days=0')['revenue_by_day'])); // all time still draws the last 30 days

        $week = $this->summary($admin, '?days=7');
        $all = $this->summary($admin, '?days=0');
        $this->assertLessThanOrEqual($all['payments']['gross'] + 0.005, $week['payments']['gross']);
        $this->assertLessThanOrEqual($all['tickets_sold'], $week['tickets_sold']);
    }

    public function test_top_customers_beat_the_average_and_promotions_are_listed(): void
    {
        $report = $this->summary($this->login('admin@qissa.pk'), '?days=30');
        $top = $report['top_customers'];
        $this->assertGreaterThan(0, $top['average']);
        $this->assertNotEmpty($top['customers']);
        $this->assertLessThanOrEqual(10, count($top['customers']));
        $values = array_column($top['customers'], 'value');
        foreach ($values as $v) {
            $this->assertGreaterThanOrEqual($top['average'] - 0.01, $v);
        }
        $sorted = $values;
        rsort($sorted);
        $this->assertSame($sorted, $values);

        $promoCount = (int) DB::selectOne('SELECT COUNT(*) AS n FROM promotion')->n;
        $this->assertCount($promoCount, $report['promotions']);

        foreach ($report['occupancy_by_slot'] as $slot) {
            $this->assertMatchesRegularExpression('/^\d\d:\d\d$/', $slot['label']);
            $this->assertGreaterThanOrEqual(0, $slot['value']);
        }
    }
}
