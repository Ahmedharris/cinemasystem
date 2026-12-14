<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\BookingHelpers;
use App\Http\Controllers\Concerns\LogsAudit;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Module 8 - Food menu and food orders.
 * Tables used: food_item, food_order, order_detail (+ booking, showtime, screen, audit_log).
 *
 *  Public ........ GET    /api/food                      the menu (sold-out items included, so the site can say "Sold out")
 *  Admin/Manager . GET    /api/food/all                  the menu with the units sold of each item
 *                  POST   /api/food                      PUT /api/food/{id}        DELETE /api/food/{id}
 *                  PUT    /api/food-orders/{id}/status   move an order along: PLACED -> PREPARING -> READY -> COLLECTED
 *
 * Customers create food orders while booking (Module 6: PUT /api/bookings/{id}/food); the price of every line is
 * copied into order_detail.unit_price at that moment, so changing the menu price never changes an old order.
 * A manager prepares the orders of their own cinema only.
 */
class FoodController extends Controller
{
    use BookingHelpers;
    use LogsAudit;

    private const CATEGORIES = ['SNACKS', 'MEALS', 'DRINKS', 'DESSERTS', 'COMBOS'];

    /** The only moves allowed (one step forward at a time). */
    private const NEXT = ['PLACED' => 'PREPARING', 'PREPARING' => 'READY', 'READY' => 'COLLECTED'];

    /* ---------------------------------------------------------------- GET /api/food */
    public function index(): JsonResponse
    {
        return response()->json(['food' => $this->menu(false)]);
    }

    /* ------------------------------------------------------------ GET /api/food/all */
    public function all(): JsonResponse
    {
        return response()->json(['food' => $this->menu(true)]);
    }

    /* --------------------------------------------------------------- POST /api/food */
    public function store(Request $request): JsonResponse
    {
        $data = $this->validateItem($request);
        if ($error = $this->nameTaken($data['item_name'], 0)) {
            return $error;
        }

        $stock = $data['stock_quantity'] ?? ($data['availability_status'] === 'UNAVAILABLE' ? 0 : 100);
        $status = $stock === 0 ? 'UNAVAILABLE' : $data['availability_status'];

        DB::insert(
            'INSERT INTO food_item (item_name, category, description, emoji, current_price, stock_quantity, availability_status) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$data['item_name'], $data['category'], $data['description'], $data['emoji'], $data['current_price'], $stock, $status]
        );
        $id = (int) DB::getPdo()->lastInsertId();
        $created = $this->find($id);
        $this->audit($request, $this->actorId($request), 'CREATE', 'food_item', $id, null, (array) $created);

        return response()->json(['item' => $created], 201);
    }

    /* ------------------------------------------------------------ PUT /api/food/{id} */
    public function update(Request $request, int $id): JsonResponse
    {
        $before = $this->find($id);
        if (! $before) {
            return response()->json(['message' => 'Menu item not found.'], 404);
        }
        $data = $this->validateItem($request);
        if ($error = $this->nameTaken($data['item_name'], $id)) {
            return $error;
        }

        $stock = $data['stock_quantity'] ?? ($data['availability_status'] === 'AVAILABLE' && (int) $before->stock_quantity === 0 ? 100 : (int) $before->stock_quantity);
        $status = $stock === 0 ? 'UNAVAILABLE' : $data['availability_status'];

        DB::update(
            'UPDATE food_item SET item_name = ?, category = ?, description = ?, emoji = ?, current_price = ?, stock_quantity = ?, availability_status = ? WHERE food_item_id = ?',
            [$data['item_name'], $data['category'], $data['description'], $data['emoji'], $data['current_price'], $stock, $status, $id]
        );
        $after = $this->find($id);
        $this->audit($request, $this->actorId($request), 'UPDATE', 'food_item', $id, (array) $before, (array) $after);

        return response()->json(['item' => $after]);
    }

    /* --------------------------------------------------------- DELETE /api/food/{id} */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $item = $this->find($id);
        if (! $item) {
            return response()->json(['message' => 'Menu item not found.'], 404);
        }
        try {
            DB::delete('DELETE FROM food_item WHERE food_item_id = ?', [$id]);
        } catch (QueryException $e) {
            if ($e->getCode() === '23000') { // order_detail still points at it
                return response()->json(['message' => 'This item was ordered before and cannot be deleted. Mark it as sold out instead.'], 409);
            }
            throw $e;
        }
        $this->audit($request, $this->actorId($request), 'DELETE', 'food_item', $id, (array) $item, null);

        return response()->json(['message' => 'Menu item deleted.']);
    }

    /* ---------------------------------------------- PUT /api/food-orders/{id}/status */
    public function setOrderStatus(Request $request, int $id): JsonResponse
    {
        $me = $request->attributes->get('auth_user');
        $data = $request->validate(['status' => ['required', Rule::in(array_values(self::NEXT))]]);

        $order = DB::selectOne(
            'SELECT o.food_order_id, o.booking_id, o.order_status, b.booking_status, sc.cinema_id
               FROM food_order o
               JOIN booking b ON b.booking_id = o.booking_id
               JOIN showtime s ON s.showtime_id = b.showtime_id
               JOIN screen sc ON sc.screen_id = s.screen_id
              WHERE o.food_order_id = ?',
            [$id]
        );
        if (! $order || ! $this->staffMayAccess($me, (int) $order->cinema_id)) {
            $this->fail('Order not found.', 404); // do not reveal the orders of other cinemas
        }
        if ($order->booking_status !== 'CONFIRMED' || $order->order_status === 'CANCELLED') {
            $this->fail('This order was cancelled or its booking is not paid.', 409);
        }
        if ((self::NEXT[$order->order_status] ?? null) !== $data['status']) {
            $this->fail("An order that is {$order->order_status} cannot move to {$data['status']}.", 409);
        }

        // The old status is part of the WHERE clause, so two screens pressing the button together move it only once.
        $changed = DB::update(
            'UPDATE food_order SET order_status = ? WHERE food_order_id = ? AND order_status = ?',
            [$data['status'], $id, $order->order_status]
        );
        if ($changed !== 1) {
            $this->fail('Somebody else just changed this order. Reload the board.', 409);
        }
        $this->audit($request, $me->user_id, 'UPDATE', 'food_order', $id, ['order_status' => $order->order_status], ['order_status' => $data['status']]);

        return response()->json(['food_order_id' => $id, 'order_status' => $data['status']] + $this->bundleOf((int) $order->booking_id));
    }

    /* ------------------------------------------------------------------------- helpers */

    private function actorId(Request $request): int
    {
        return (int) $request->attributes->get('auth_user')->user_id;
    }

    private function menu(bool $withSales): array
    {
        $sold = $withSales
            ? ", COALESCE((SELECT SUM(d.quantity) FROM order_detail d JOIN food_order o ON o.food_order_id = d.food_order_id
                            JOIN booking b ON b.booking_id = o.booking_id
                           WHERE d.food_item_id = f.food_item_id AND o.order_status <> 'CANCELLED' AND b.booking_status = 'CONFIRMED'), 0) AS units_sold"
            : '';

        return array_map(function ($f) {
            $f->current_price = (float) $f->current_price;
            $f->stock_quantity = (int) $f->stock_quantity;
            if (isset($f->units_sold)) {
                $f->units_sold = (int) $f->units_sold;
            }

            return $f;
        }, DB::select(
            "SELECT f.food_item_id, f.item_name, f.category, f.description, f.emoji, f.current_price, f.stock_quantity, f.availability_status $sold
               FROM food_item f ORDER BY f.food_item_id"
        ));
    }

    private function find(int $id): ?object
    {
        $item = DB::selectOne(
            'SELECT food_item_id, item_name, category, description, emoji, current_price, stock_quantity, availability_status FROM food_item WHERE food_item_id = ?',
            [$id]
        );
        if ($item) {
            $item->current_price = (float) $item->current_price;
            $item->stock_quantity = (int) $item->stock_quantity;
        }

        return $item;
    }

    private function validateItem(Request $request): array
    {
        $data = $request->validate([
            'item_name' => ['required', 'string', 'min:2', 'max:120'],
            'category' => ['required', Rule::in(self::CATEGORIES)],
            'description' => ['nullable', 'string', 'max:255'],
            'emoji' => ['nullable', 'string', 'max:16'],
            'current_price' => ['required', 'numeric', 'min:1', 'max:99999'],
            'stock_quantity' => ['nullable', 'integer', 'min:0', 'max:999999'],
            'availability_status' => ['required', Rule::in(['AVAILABLE', 'UNAVAILABLE'])],
        ]);
        $data['item_name'] = trim($data['item_name']);
        $data['description'] = isset($data['description']) && trim($data['description']) !== '' ? trim($data['description']) : null;
        $data['emoji'] = isset($data['emoji']) && trim($data['emoji']) !== '' ? trim($data['emoji']) : '🍽️';
        $data['stock_quantity'] = array_key_exists('stock_quantity', $data) && $data['stock_quantity'] !== null ? (int) $data['stock_quantity'] : null;

        return $data;
    }

    /** item_name is UNIQUE in the table: answer with a friendly field error instead of a database error. */
    private function nameTaken(string $name, int $exceptId): ?JsonResponse
    {
        $row = DB::selectOne('SELECT food_item_id FROM food_item WHERE item_name = ? AND food_item_id <> ?', [$name, $exceptId]);

        return $row ? response()->json(['message' => 'An item with this name already exists.', 'errors' => ['item_name' => ['An item with this name already exists.']]], 422) : null;
    }
}
