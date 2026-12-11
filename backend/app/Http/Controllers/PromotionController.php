<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\LogsAudit;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Module 5 - Promotions (promo codes).
 * Tables used: promotion (+ booking to count redemptions, audit_log).
 *
 *  Public ........ GET    /api/promotions          only codes that can be used right now
 *  Admin/Manager . GET    /api/promotions/all      every code with its redemption count
 *                  POST   /api/promotions          PUT /api/promotions/{id}          DELETE /api/promotions/{id}
 *
 * Checking a code against a basket (minimum order, limits, discount amount) happens in the
 * Booking module, where the basket exists.
 */
class PromotionController extends Controller
{
    use LogsAudit;

    /** Bookings that count as one redemption. */
    private const COUNTED = "('CONFIRMED', 'PENDING')";

    /* ------------------------------------------------------------ GET /api/promotions */
    public function index(): JsonResponse
    {
        $now = Carbon::now()->format('Y-m-d H:i:s');
        $rows = DB::select(
            'SELECT p.promotion_id, p.promo_code, p.description, p.discount_type, p.discount_value, p.max_discount,
                    p.min_order_amount, p.valid_from, p.valid_to, p.usage_limit_total, p.is_active
               FROM promotion p
              WHERE p.is_active = 1 AND p.valid_from <= ? AND p.valid_to >= ?
                AND (p.usage_limit_total IS NULL
                     OR (SELECT COUNT(*) FROM booking b WHERE b.promotion_id = p.promotion_id AND b.booking_status IN '.self::COUNTED.') < p.usage_limit_total)
              ORDER BY p.valid_to, p.promotion_id',
            [$now, $now]
        );

        return response()->json(['promotions' => $rows]);
    }

    /* -------------------------------------------------------- GET /api/promotions/all */
    public function all(): JsonResponse
    {
        $rows = DB::select(
            'SELECT p.promotion_id, p.promo_code, p.description, p.discount_type, p.discount_value, p.max_discount,
                    p.min_order_amount, p.valid_from, p.valid_to, p.usage_limit_total, p.is_active,
                    (SELECT COUNT(*) FROM booking b WHERE b.promotion_id = p.promotion_id AND b.booking_status IN '.self::COUNTED.') AS used_count
               FROM promotion p
              ORDER BY p.valid_to DESC, p.promotion_id DESC'
        );

        return response()->json(['promotions' => $rows]);
    }

    /* ---------------------------------------------------------------- POST /api/promotions */
    public function store(Request $request): JsonResponse
    {
        $data = $this->validatePromotion($request);
        if ($error = $this->checkRules($data, 0)) {
            return $error;
        }
        $v = $this->values($data);

        DB::insert(
            'INSERT INTO promotion (promo_code, description, discount_type, discount_value, max_discount, min_order_amount,
                                    valid_from, valid_to, usage_limit_total, is_active)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            $v
        );
        $id = (int) DB::getPdo()->lastInsertId();
        $created = $this->find($id);
        $this->audit($request, $this->actorId($request), 'CREATE', 'promotion', $id, null, $this->auditView($created));

        return response()->json(['promotion' => $created], 201);
    }

    /* ------------------------------------------------------------ PUT /api/promotions/{id} */
    public function update(Request $request, int $id): JsonResponse
    {
        $before = $this->find($id);
        if (! $before) {
            return response()->json(['message' => 'Promotion not found.'], 404);
        }
        $data = $this->validatePromotion($request);
        if ($error = $this->checkRules($data, $id)) {
            return $error;
        }

        DB::update(
            'UPDATE promotion
                SET promo_code = ?, description = ?, discount_type = ?, discount_value = ?, max_discount = ?,
                    min_order_amount = ?, valid_from = ?, valid_to = ?, usage_limit_total = ?, is_active = ?
              WHERE promotion_id = ?',
            [...$this->values($data), $id]
        );
        $after = $this->find($id);
        $this->audit($request, $this->actorId($request), 'UPDATE', 'promotion', $id, $this->auditView($before), $this->auditView($after));

        return response()->json(['promotion' => $after]);
    }

    /* --------------------------------------------------------- DELETE /api/promotions/{id} */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $promotion = $this->find($id);
        if (! $promotion) {
            return response()->json(['message' => 'Promotion not found.'], 404);
        }
        try {
            DB::delete('DELETE FROM promotion WHERE promotion_id = ?', [$id]);
        } catch (QueryException $e) {
            if ($e->getCode() === '23000') { // booking.promotion_id still points here
                return response()->json(['message' => 'This code was used in a booking and cannot be deleted. Pause it instead.'], 409);
            }
            throw $e;
        }
        $this->audit($request, $this->actorId($request), 'DELETE', 'promotion', $id, $this->auditView($promotion), null);

        return response()->json(['message' => 'Promotion deleted.']);
    }

    /* ------------------------------------------------------------------------- helpers */

    private function actorId(Request $request): int
    {
        return $request->attributes->get('auth_user')->user_id;
    }

    private function validatePromotion(Request $request): array
    {
        return $request->validate([
            'promo_code' => ['required', 'string', 'regex:/^[A-Za-z0-9]{3,20}$/'],
            'description' => ['required', 'string', 'max:255'],
            'discount_type' => ['required', Rule::in(['PERCENT', 'FLAT'])],
            'discount_value' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'max_discount' => ['nullable', 'numeric', 'gt:0', 'max:99999999'],
            'min_order_amount' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'valid_from' => ['required', 'date_format:Y-m-d H:i:s'],
            'valid_to' => ['required', 'date_format:Y-m-d H:i:s', 'after:valid_from'],
            'usage_limit_total' => ['nullable', 'integer', 'min:1'],
            'is_active' => ['required', 'boolean'],
        ], [
            'promo_code.regex' => 'Use 3-20 letters or numbers.',
            'valid_to.after' => 'Must be after the start date.',
        ]);
    }

    /** Rules that need the database or two fields together. Returns an error response or null. */
    private function checkRules(array $d, int $ignoreId): ?JsonResponse
    {
        if ($d['discount_type'] === 'PERCENT' && (float) $d['discount_value'] > 100) {
            return $this->fieldError('discount_value', 'A percentage cannot exceed 100.');
        }
        $dup = DB::selectOne(
            'SELECT promotion_id FROM promotion WHERE LOWER(promo_code) = LOWER(?) AND promotion_id <> ?',
            [$d['promo_code'], $ignoreId]
        );

        return $dup ? $this->fieldError('promo_code', 'This code already exists.') : null;
    }

    /** Column values in table order; a flat discount has no cap. */
    private function values(array $d): array
    {
        $percent = $d['discount_type'] === 'PERCENT';

        return [
            strtoupper($d['promo_code']), trim($d['description']), $d['discount_type'], round((float) $d['discount_value'], 2),
            $percent && isset($d['max_discount']) ? round((float) $d['max_discount'], 2) : null,
            round((float) $d['min_order_amount'], 2), $d['valid_from'], $d['valid_to'],
            $d['usage_limit_total'] ?? null, filter_var($d['is_active'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
        ];
    }

    private function find(int $id): ?object
    {
        return DB::selectOne(
            'SELECT p.promotion_id, p.promo_code, p.description, p.discount_type, p.discount_value, p.max_discount,
                    p.min_order_amount, p.valid_from, p.valid_to, p.usage_limit_total, p.is_active,
                    (SELECT COUNT(*) FROM booking b WHERE b.promotion_id = p.promotion_id AND b.booking_status IN '.self::COUNTED.') AS used_count
               FROM promotion p WHERE p.promotion_id = ?',
            [$id]
        );
    }

    private function auditView(object $p): array
    {
        return [
            'promo_code' => $p->promo_code, 'discount_type' => $p->discount_type, 'discount_value' => (float) $p->discount_value,
            'max_discount' => $p->max_discount !== null ? (float) $p->max_discount : null, 'min_order_amount' => (float) $p->min_order_amount,
            'valid_from' => $p->valid_from, 'valid_to' => $p->valid_to, 'usage_limit_total' => $p->usage_limit_total,
            'is_active' => (int) $p->is_active,
        ];
    }

    private function fieldError(string $field, string $message): JsonResponse
    {
        return response()->json(['message' => $message, 'errors' => [$field => [$message]]], 422);
    }
}
