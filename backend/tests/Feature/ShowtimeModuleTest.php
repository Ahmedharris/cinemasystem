<?php

namespace Tests\Feature;

use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Module 4 (showtimes and pricing). Needs the seeded data (php artisan db:seed).
 * DatabaseTransactions rolls back everything a test writes.
 */
class ShowtimeModuleTest extends TestCase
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

    /** 05:00 on a day a few days ahead: far from the automatic 11:30-23:30 timetable. */
    private function earlyStart(int $daysAhead = 3): string
    {
        return Carbon::today()->addDays($daysAhead)->setTime(5, 0)->format('Y-m-d H:i:s');
    }

    private function body(array $over = []): array
    {
        return array_merge([
            'movie_id' => 1, 'screen_id' => 1, 'start_time' => $this->earlyStart(), 'audio_language' => 'English',
            'subtitle_language' => 'Urdu', 'base_price' => 900, 'prices' => [1 => 900, 2 => 1100, 3 => 1400],
        ], $over);
    }

    public function test_showtimes_are_public_and_the_timetable_is_filled(): void
    {
        $res = $this->getJson('/api/showtimes')->assertOk();
        $this->assertNotEmpty($res->json('showtimes'));
        $this->assertNotEmpty($res->json('prices'));
        // today and the next 6 days have the standard shows: 6 screens x 4 slots a day
        $perDay = DB::selectOne("SELECT COUNT(*) n FROM showtime WHERE created_by IS NULL AND DATE(start_time) = ? AND show_status <> 'CANCELLED'", [Carbon::today()->addDays(2)->format('Y-m-d')])->n;
        $this->assertGreaterThanOrEqual(24, (int) $perDay);
        // every show has one price per seat category
        $this->assertSame(0, (int) DB::selectOne(
            'SELECT COUNT(*) n FROM showtime s WHERE (SELECT COUNT(*) FROM showtime_price p WHERE p.showtime_id = s.showtime_id) <> 3'
        )->n);
    }

    public function test_admin_schedules_a_show_with_end_time_prices_and_audit(): void
    {
        $res = $this->as('admin@qissa.pk')->postJson('/api/showtimes', $this->body())->assertCreated();
        $id = $res->json('showtime.showtime_id');
        $movie = DB::selectOne('SELECT duration_minutes d FROM movie WHERE movie_id = 1');
        $expectedEnd = Carbon::parse($this->earlyStart())->addMinutes($movie->d + 15)->format('Y-m-d H:i:s');
        $this->assertSame($expectedEnd, $res->json('showtime.end_time'));
        $this->assertSame('ON_SALE', $res->json('showtime.show_status'));
        $this->assertCount(3, $res->json('prices'));
        $this->assertSame(1, (int) DB::selectOne("SELECT COUNT(*) n FROM audit_log WHERE action = 'CREATE' AND entity_name = 'showtime' AND entity_id = ?", [(string) $id])->n);
    }

    public function test_prices_default_from_the_category_multipliers(): void
    {
        $id = $this->as('admin@qissa.pk')->postJson('/api/showtimes', $this->body(['prices' => null, 'base_price' => 1000, 'start_time' => $this->earlyStart(4)]))
            ->assertCreated()->json('showtime.showtime_id');
        $price = fn ($cat) => (float) DB::selectOne('SELECT price FROM showtime_price WHERE showtime_id = ? AND seat_category_id = ?', [$id, $cat])->price;
        $this->assertSame(1000.0, $price(1));
        $this->assertSame(1250.0, $price(2));
        $this->assertSame(1600.0, $price(3));
    }

    public function test_overlaps_past_times_and_bad_movies_are_rejected(): void
    {
        $admin = fn () => $this->as('admin@qissa.pk');
        $admin()->postJson('/api/showtimes', $this->body())->assertCreated();
        $admin()->postJson('/api/showtimes', $this->body(['start_time' => Carbon::parse($this->earlyStart())->addMinutes(30)->format('Y-m-d H:i:s')]))
            ->assertStatus(422)->assertJsonValidationErrors('start_time');
        $admin()->postJson('/api/showtimes', $this->body(['start_time' => Carbon::now()->subDay()->format('Y-m-d H:i:s')]))
            ->assertStatus(422)->assertJsonPath('errors.start_time.0', 'Start time must be in the future.');
        $admin()->postJson('/api/showtimes', $this->body(['movie_id' => 7, 'start_time' => $this->earlyStart(5)])) // coming soon
            ->assertStatus(422)->assertJsonValidationErrors('movie_id');
        $admin()->postJson('/api/showtimes', $this->body(['screen_id' => 999, 'start_time' => $this->earlyStart(5)]))
            ->assertStatus(422)->assertJsonValidationErrors('screen_id');
    }

    public function test_a_manager_is_limited_to_their_own_cinema(): void
    {
        // manager.lahore belongs to cinema 1 (screens 1-2); screen 3 is in Karachi
        $this->as('manager.lahore@qissa.pk')->postJson('/api/showtimes', $this->body(['screen_id' => 3, 'start_time' => $this->earlyStart(6)]))->assertStatus(403);
        $this->as('manager.lahore@qissa.pk')->postJson('/api/showtimes', $this->body(['screen_id' => 2, 'start_time' => $this->earlyStart(6)]))->assertCreated();
        $this->as('boxoffice.lahore@qissa.pk')->postJson('/api/showtimes', $this->body())->assertStatus(403);
        $this->flushHeaders()->postJson('/api/showtimes', $this->body())->assertStatus(401);
    }

    public function test_update_changes_status_and_prices_and_cancel_is_final(): void
    {
        $admin = fn () => $this->as('admin@qissa.pk');
        $id = $admin()->postJson('/api/showtimes', $this->body())->assertCreated()->json('showtime.showtime_id');

        $admin()->putJson("/api/showtimes/$id", ['show_status' => 'DRAFT', 'base_price' => 950, 'prices' => [1 => 950, 2 => 1190, 3 => 1520]])
            ->assertOk()->assertJsonPath('showtime.show_status', 'DRAFT');
        $this->assertSame(1190.0, (float) DB::selectOne('SELECT price FROM showtime_price WHERE showtime_id = ? AND seat_category_id = 2', [$id])->price);
        $admin()->putJson("/api/showtimes/$id", ['show_status' => 'SOLD_OUT', 'base_price' => 950, 'prices' => [1 => 950]])->assertStatus(422);

        $admin()->postJson("/api/showtimes/$id/cancel")->assertOk()->assertJsonPath('show_status', 'CANCELLED');
        $admin()->postJson("/api/showtimes/$id/cancel")->assertStatus(409);
        $admin()->putJson("/api/showtimes/$id", ['show_status' => 'ON_SALE', 'base_price' => 950, 'prices' => [1 => 950]])->assertStatus(409);
        $admin()->postJson('/api/showtimes/999999/cancel')->assertStatus(404);

        // a cancelled show frees the time for other shows, but the exact same start time is kept for history
        $admin()->postJson('/api/showtimes', $this->body())->assertStatus(422)->assertJsonValidationErrors('start_time');
        $admin()->postJson('/api/showtimes', $this->body(['start_time' => Carbon::parse($this->earlyStart())->addMinutes(10)->format('Y-m-d H:i:s')]))->assertCreated();
    }
}
