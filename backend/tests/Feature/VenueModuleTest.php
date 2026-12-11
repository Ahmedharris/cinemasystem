<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Module 3 (cinemas, screens, seats). Needs the seeded data (php artisan db:seed).
 * DatabaseTransactions rolls back everything a test writes.
 */
class VenueModuleTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    private function as(string $email): static
    {
        $this->flushHeaders();
        $token = $this->postJson('/api/auth/login', ['email' => $email, 'password' => 'demo1234'])->assertOk()->json('token');

        return $this->flushHeaders()->withHeader('Authorization', 'Bearer '.$token);
    }

    public function test_venues_are_public_and_contain_seats(): void
    {
        $res = $this->getJson('/api/venues')->assertOk();
        $this->assertGreaterThanOrEqual(3, count($res->json('cinemas')));
        $this->assertGreaterThanOrEqual(6, count($res->json('screens')));
        $this->assertCount(3, $res->json('seat_categories'));
        $this->assertGreaterThanOrEqual(572, count($res->json('seats'))); // 96+140+96+48+96+96
    }

    public function test_demo_screen_seat_ids_are_stable(): void
    {
        // screen 2 (IMAX, 10x14) starts right after screen 1's 96 seats
        $first = DB::selectOne("SELECT seat_id FROM seat WHERE screen_id = 2 AND row_label = 'A' AND seat_number = 1");
        $this->assertSame(97, (int) $first->seat_id);
        $this->assertSame(3, (int) DB::selectOne("SELECT seat_category_id c FROM seat WHERE screen_id = 1 AND row_label = 'H' AND seat_number = 1")->c);
    }

    public function test_admin_manages_cinema_with_validation_and_audit(): void
    {
        $admin = fn () => $this->as('admin@qissa.pk');
        $body = ['cinema_name' => 'QISSA Test', 'city' => 'Multan', 'address' => 'Cantt Road', 'contact_number' => '061-111', 'cinema_status' => 'ACTIVE'];

        $id = $admin()->postJson('/api/cinemas', $body)->assertCreated()->json('cinema.cinema_id');
        $admin()->postJson('/api/cinemas', $body)->assertStatus(422)->assertJsonValidationErrors('cinema_name');
        $admin()->putJson("/api/cinemas/$id", array_merge($body, ['cinema_status' => 'CLOSED']))->assertOk()->assertJsonPath('cinema.cinema_status', 'CLOSED');
        $this->assertSame(2, DB::selectOne("SELECT COUNT(*) n FROM audit_log WHERE entity_name = 'cinema' AND entity_id = ?", [(string) $id])->n);
        $admin()->deleteJson("/api/cinemas/$id")->assertOk();
        $admin()->deleteJson('/api/cinemas/1')->assertStatus(409); // has screens and staff
    }

    public function test_only_admin_can_change_venues(): void
    {
        $body = ['cinema_name' => 'X Cinema', 'city' => 'Quetta', 'address' => 'Somewhere', 'contact_number' => '081-1', 'cinema_status' => 'ACTIVE'];
        $this->as('manager.lahore@qissa.pk')->postJson('/api/cinemas', $body)->assertStatus(403);
        $this->flushHeaders()->postJson('/api/cinemas', $body)->assertStatus(401);
    }

    public function test_screen_creation_generates_seats_and_layout_can_be_edited(): void
    {
        $admin = fn () => $this->as('admin@qissa.pk');

        $id = $admin()->postJson('/api/screens', ['cinema_id' => 3, 'screen_name' => 'Test Screen', 'screen_type' => 'STANDARD', 'rows' => 4, 'cols' => 6])
            ->assertCreated()->json('screen.screen_id');
        $this->assertSame(24, (int) DB::selectOne('SELECT COUNT(*) n FROM seat WHERE screen_id = ?', [$id])->n);
        $this->assertSame(24, (int) DB::selectOne('SELECT total_seats t FROM screen WHERE screen_id = ?', [$id])->t);
        $admin()->postJson('/api/screens', ['cinema_id' => 3, 'screen_name' => 'test screen', 'screen_type' => '3D', 'rows' => 4, 'cols' => 6])
            ->assertStatus(422)->assertJsonValidationErrors('screen_name');

        $seatId = (int) DB::selectOne("SELECT seat_id FROM seat WHERE screen_id = ? AND row_label = 'A' AND seat_number = 1", [$id])->seat_id;
        $admin()->putJson("/api/screens/$id/seats", ['changes' => [$seatId => ['seat_category_id' => 2, 'seat_status' => 'BROKEN']]])->assertOk();
        $row = DB::selectOne('SELECT seat_category_id c, seat_status s FROM seat WHERE seat_id = ?', [$seatId]);
        $this->assertSame([2, 'BROKEN'], [(int) $row->c, $row->s]);

        // a seat of another screen is rejected
        $other = (int) DB::selectOne('SELECT seat_id FROM seat WHERE screen_id = 1 LIMIT 1')->seat_id;
        $admin()->putJson("/api/screens/$id/seats", ['changes' => [$other => ['seat_category_id' => 1, 'seat_status' => 'ACTIVE']]])->assertStatus(422);

        $admin()->putJson("/api/screens/$id", ['screen_name' => 'Renamed', 'screen_type' => 'VIP', 'screen_status' => 'MAINTENANCE'])
            ->assertOk()->assertJsonPath('screen.screen_status', 'MAINTENANCE');
        $admin()->deleteJson("/api/screens/$id")->assertOk();
        $this->assertSame(0, (int) DB::selectOne('SELECT COUNT(*) n FROM seat WHERE screen_id = ?', [$id])->n);
    }

    public function test_seat_category_multiplier_is_validated(): void
    {
        $admin = fn () => $this->as('admin@qissa.pk');
        $admin()->putJson('/api/seat-categories/2', ['price_multiplier' => 9])->assertStatus(422);
        $admin()->putJson('/api/seat-categories/2', ['price_multiplier' => 1.5])->assertOk()->assertJsonPath('seat_category.price_multiplier', 1.5);
        $admin()->putJson('/api/seat-categories/99', ['price_multiplier' => 1.5])->assertStatus(404);
    }
}
