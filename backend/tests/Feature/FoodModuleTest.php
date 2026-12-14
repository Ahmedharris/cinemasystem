<?php

namespace Tests\Feature;

use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Module 8 (food menu and food orders). Needs the seeded data (php artisan db:seed).
 */
class FoodModuleTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    private function login(string $email): string
    {
        $this->flushHeaders();

        return $this->postJson('/api/auth/login', ['email' => $email, 'password' => 'demo1234'])->assertOk()->json('token');
    }

    private function as(string $token): static
    {
        return $this->flushHeaders()->withHeader('Authorization', 'Bearer '.$token);
    }

    /** A customer pays for 2 Lahore seats with 2 popcorns + a drink: returns [customerToken, bookingId, foodOrderId]. */
    private function paidBookingWithFood(): array
    {
        $this->flushHeaders();
        $token = $this->postJson('/api/auth/register', ['full_name' => 'Snack Fan', 'email' => 'snack'.bin2hex(random_bytes(3)).'@example.com', 'password' => 'secret1'])->assertCreated()->json('token');
        $show = DB::selectOne(
            "SELECT s.showtime_id, s.screen_id FROM showtime s JOIN screen sc ON sc.screen_id = s.screen_id
              WHERE s.show_status = 'ON_SALE' AND sc.cinema_id = 1 AND s.start_time > ? ORDER BY s.start_time DESC LIMIT 1",
            [Carbon::now()->addDays(3)->format('Y-m-d H:i:s')]
        );
        $seats = array_map(fn ($r) => (int) $r->seat_id, DB::select("SELECT seat_id FROM seat WHERE screen_id = ? AND seat_status = 'ACTIVE' ORDER BY seat_id LIMIT 2", [$show->screen_id]));
        $id = $this->as($token)->postJson('/api/bookings', ['showtime_id' => $show->showtime_id, 'seat_ids' => $seats])->assertCreated()->json('booking.booking_id');
        $this->as($token)->putJson("/api/bookings/$id/food", ['items' => [1 => 2, 7 => 1]])->assertOk();
        $this->as($token)->postJson("/api/bookings/$id/pay", ['method' => 'CARD'])->assertOk()->assertJsonPath('ok', true);
        $orderId = (int) DB::selectOne('SELECT food_order_id FROM food_order WHERE booking_id = ?', [$id])->food_order_id;

        return [$token, $id, $orderId];
    }

    public function test_the_menu_is_public_and_has_icons_and_sold_out_items(): void
    {
        $res = $this->getJson('/api/food')->assertOk();
        $menu = collect($res->json('food'));
        $this->assertGreaterThanOrEqual(12, $menu->count());
        $this->assertSame('🍿', $menu->firstWhere('food_item_id', 1)['emoji']);
        $this->assertSame('AVAILABLE', $menu->firstWhere('food_item_id', 10)['availability_status']);
        $this->assertGreaterThan(0, $menu->firstWhere('food_item_id', 10)['stock_quantity']);
        $price = $menu->firstWhere('food_item_id', 1)['current_price'];
        $this->assertTrue(is_int($price) || is_float($price)); // a number, not a string
        $this->assertArrayNotHasKey('units_sold', $menu->first());
    }

    public function test_only_admin_and_manager_manage_the_menu(): void
    {
        $body = ['item_name' => 'Test Wrap', 'category' => 'MEALS', 'current_price' => 500, 'availability_status' => 'AVAILABLE'];
        $this->flushHeaders()->postJson('/api/food', $body)->assertStatus(401);
        $this->as($this->login('boxoffice.lahore@qissa.pk'))->postJson('/api/food', $body)->assertStatus(403);
        $this->as($this->login('boxoffice.lahore@qissa.pk'))->getJson('/api/food/all')->assertStatus(403);
        [$customer] = $this->paidBookingWithFood();
        $this->as($customer)->postJson('/api/food', $body)->assertStatus(403);
        $this->as($this->login('manager.lahore@qissa.pk'))->postJson('/api/food', $body)->assertCreated();
    }

    public function test_admin_adds_edits_and_deletes_an_item_with_validation_and_audit(): void
    {
        $admin = $this->login('admin@qissa.pk');

        $this->as($admin)->postJson('/api/food', ['item_name' => 'X', 'category' => 'PIZZA', 'current_price' => 0, 'availability_status' => 'MAYBE'])
            ->assertStatus(422)->assertJsonValidationErrors(['item_name', 'category', 'current_price', 'availability_status']);

        $res = $this->as($admin)->postJson('/api/food', ['item_name' => '  Spicy Wings  ', 'category' => 'MEALS', 'description' => ' Hot ', 'current_price' => 799.5, 'availability_status' => 'AVAILABLE'])->assertCreated();
        $id = $res->json('item.food_item_id');
        $this->assertSame('Spicy Wings', $res->json('item.item_name'));
        $this->assertSame('Hot', $res->json('item.description'));
        $this->assertSame('🍽️', $res->json('item.emoji')); // default icon
        $this->assertEquals(799.5, $res->json('item.current_price'));

        $this->as($admin)->postJson('/api/food', ['item_name' => 'Spicy Wings', 'category' => 'MEALS', 'current_price' => 1, 'availability_status' => 'AVAILABLE'])
            ->assertStatus(422)->assertJsonValidationErrors(['item_name']);

        $this->as($admin)->putJson("/api/food/$id", ['item_name' => 'Spicy Wings XL', 'category' => 'MEALS', 'emoji' => '🍗', 'current_price' => 950, 'availability_status' => 'UNAVAILABLE'])
            ->assertOk()->assertJsonPath('item.emoji', '🍗')->assertJsonPath('item.availability_status', 'UNAVAILABLE');
        $this->as($admin)->putJson('/api/food/999999', ['item_name' => 'Nope', 'category' => 'MEALS', 'current_price' => 5, 'availability_status' => 'AVAILABLE'])->assertStatus(404);
        // renaming an item to its own name is fine, taking another item's name is not
        $this->as($admin)->putJson("/api/food/$id", ['item_name' => 'Caramel Popcorn', 'category' => 'MEALS', 'current_price' => 5, 'availability_status' => 'AVAILABLE'])->assertStatus(422);

        $this->as($admin)->deleteJson("/api/food/$id")->assertOk();
        $this->assertNull(DB::selectOne('SELECT food_item_id FROM food_item WHERE food_item_id = ?', [$id]));
        $this->as($admin)->deleteJson("/api/food/$id")->assertStatus(404);

        $actions = array_map(fn ($r) => $r->action, DB::select("SELECT action FROM audit_log WHERE entity_name = 'food_item' AND entity_id = ? ORDER BY audit_id", [(string) $id]));
        $this->assertSame(['CREATE', 'UPDATE', 'DELETE'], $actions);
    }

    public function test_an_item_that_was_ordered_cannot_be_deleted_and_sales_are_counted(): void
    {
        $admin = $this->login('admin@qissa.pk');
        $before = collect($this->as($admin)->getJson('/api/food/all')->assertOk()->json('food'))->firstWhere('food_item_id', 1)['units_sold'];

        [$customer, $id] = $this->paidBookingWithFood(); // 2 salted popcorns
        $after = collect($this->as($admin)->getJson('/api/food/all')->json('food'))->firstWhere('food_item_id', 1)['units_sold'];
        $this->assertSame($before + 2, $after);

        $this->as($admin)->deleteJson('/api/food/1')->assertStatus(409);

        // a cancelled booking no longer counts as sold
        $this->as($customer)->postJson("/api/bookings/$id/cancel")->assertOk();
        $this->assertSame($before, collect($this->as($admin)->getJson('/api/food/all')->json('food'))->firstWhere('food_item_id', 1)['units_sold']);
    }

    public function test_selling_food_reduces_stock_without_finishing_it_after_one_sale(): void
    {
        $beforeStock = (int) DB::selectOne('SELECT stock_quantity FROM food_item WHERE food_item_id = 1')->stock_quantity;
        $this->assertGreaterThan(2, $beforeStock);

        [$customer, $bookingId] = $this->paidBookingWithFood(); // sells 2 of item #1 and 1 of item #7

        $afterItem1 = DB::selectOne('SELECT stock_quantity, availability_status FROM food_item WHERE food_item_id = 1');
        $this->assertSame($beforeStock - 2, (int) $afterItem1->stock_quantity);
        $this->assertSame('AVAILABLE', $afterItem1->availability_status);

        // Cancelling restores the stock
        $this->as($customer)->postJson("/api/bookings/$bookingId/cancel")->assertOk();
        $restoredItem1 = DB::selectOne('SELECT stock_quantity, availability_status FROM food_item WHERE food_item_id = 1');
        $this->assertSame($beforeStock, (int) $restoredItem1->stock_quantity);
        $this->assertSame('AVAILABLE', $restoredItem1->availability_status);
    }

    public function test_orders_move_one_step_at_a_time_inside_their_own_cinema(): void
    {
        [$customer, $bookingId, $orderId] = $this->paidBookingWithFood();
        $lahore = $this->login('manager.lahore@qissa.pk');
        $url = "/api/food-orders/$orderId/status";

        $this->assertSame('PLACED', DB::selectOne('SELECT order_status FROM food_order WHERE food_order_id = ?', [$orderId])->order_status);
        $this->as($customer)->putJson($url, ['status' => 'PREPARING'])->assertStatus(403);
        $this->as($this->login('manager.karachi@qissa.pk'))->putJson($url, ['status' => 'PREPARING'])->assertStatus(404); // other cinema
        $this->as($lahore)->putJson($url, ['status' => 'COLLECTED'])->assertStatus(409);                                  // no skipping
        $this->as($lahore)->putJson($url, ['status' => 'PLACED'])->assertStatus(422);                                     // no going back
        $this->as($lahore)->putJson('/api/food-orders/999999/status', ['status' => 'PREPARING'])->assertStatus(404);

        $res = $this->as($lahore)->putJson($url, ['status' => 'PREPARING'])->assertOk();
        $this->assertSame('PREPARING', $res->json('order_status'));
        $this->assertSame($bookingId, $res->json('booking.booking_id'));                                // the booking comes back for the browser
        $this->assertSame('PREPARING', $res->json('food_orders.0.order_status'));
        $this->as($lahore)->putJson($url, ['status' => 'PREPARING'])->assertStatus(409);                 // already there
        $this->as($lahore)->putJson($url, ['status' => 'READY'])->assertOk();
        $this->as($lahore)->putJson($url, ['status' => 'COLLECTED'])->assertOk();
        $this->as($lahore)->putJson($url, ['status' => 'COLLECTED'])->assertStatus(409);                 // finished

        $actions = DB::select("SELECT old_value, new_value FROM audit_log WHERE entity_name = 'food_order' AND entity_id = ? ORDER BY audit_id", [(string) $orderId]);
        $this->assertCount(3, $actions);
        $this->assertStringContainsString('READY', $actions[2]->old_value);
    }

    public function test_cancelled_orders_cannot_be_prepared(): void
    {
        [$customer, $bookingId, $orderId] = $this->paidBookingWithFood();
        $this->as($customer)->postJson("/api/bookings/$bookingId/cancel")->assertOk();

        $this->assertSame('CANCELLED', DB::selectOne('SELECT order_status FROM food_order WHERE food_order_id = ?', [$orderId])->order_status);
        $this->as($this->login('admin@qissa.pk'))->putJson("/api/food-orders/$orderId/status", ['status' => 'PREPARING'])->assertStatus(409);
    }
}
