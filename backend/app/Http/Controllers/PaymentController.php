<?php

namespace App\Http\Controllers;

use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Module 7 - Payments and refunds ledger (read only).
 * Tables used: payment, booking, showtime, screen, user_account.
 *
 *  GET /api/payments?days=30   every payment attempt and refund of the period + the totals (admin, manager)
 *
 * The rows themselves are written by the booking module: a payment when the customer pays or the box office sells,
 * and a refund when a booking or a show is cancelled. Refunds are never typed in by hand, so the books always
 * agree with the bookings. A manager only sees the payments of their own cinema.
 */
class PaymentController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $me = $request->attributes->get('auth_user');
        $days = max(1, min(365, (int) $request->query('days', 30)));
        $since = Carbon::now()->subDays($days)->startOfDay()->format('Y-m-d H:i:s');

        // Both queries share the same filter: the period and (for a manager) the cinema.
        $where = 'p.created_at >= ?';
        $params = [$since];
        if ($me->role !== 'ADMIN') {
            $where .= ' AND sc.cinema_id = ?';
            $params[] = (int) $me->cinema_id;
        }
        $from = 'FROM payment p
                 JOIN booking b ON b.booking_id = p.booking_id
                 JOIN showtime s ON s.showtime_id = b.showtime_id
                 JOIN screen sc ON sc.screen_id = s.screen_id';

        $payments = DB::select(
            "SELECT p.payment_id, p.booking_id, b.booking_reference, p.payment_type, p.amount, p.payment_method, p.payment_status,
                    p.transaction_reference, p.processed_by_user_id, p.created_at, p.paid_at,
                    sc.cinema_id, b.user_id, b.guest_phone, u.full_name AS customer_name, pr.full_name AS processed_by_name
               $from
               LEFT JOIN user_account u ON u.user_id = b.user_id
               LEFT JOIN user_account pr ON pr.user_id = p.processed_by_user_id
              WHERE $where
              ORDER BY p.created_at DESC, p.payment_id DESC
              LIMIT 2000",
            $params
        );

        // Totals are computed by the database over the whole period (not only the rows listed above).
        $t = DB::selectOne(
            "SELECT COALESCE(SUM(CASE WHEN p.payment_type = 'PAYMENT' AND p.payment_status = 'SUCCESS' THEN p.amount END), 0) AS gross,
                    COALESCE(SUM(CASE WHEN p.payment_type = 'REFUND'  AND p.payment_status = 'SUCCESS' THEN p.amount END), 0) AS refunds,
                    COALESCE(SUM(CASE WHEN p.payment_type = 'PAYMENT' AND p.payment_status = 'SUCCESS' THEN 1 ELSE 0 END), 0) AS payments_count,
                    COALESCE(SUM(CASE WHEN p.payment_status = 'FAILED' THEN 1 ELSE 0 END), 0) AS failed
               $from
              WHERE $where",
            $params
        );
        $byMethod = DB::select(
            "SELECT p.payment_method, SUM(p.amount) AS amount, COUNT(*) AS payments
               $from
              WHERE $where AND p.payment_type = 'PAYMENT' AND p.payment_status = 'SUCCESS'
              GROUP BY p.payment_method
              ORDER BY amount DESC",
            $params
        );

        $gross = (float) $t->gross;
        $refunds = (float) $t->refunds;

        return response()->json([
            'days' => $days,
            'summary' => [
                'gross' => $gross,
                'refunds' => $refunds,
                'net' => $gross - $refunds,
                'count' => (int) $t->payments_count,
                'failed' => (int) $t->failed,
            ],
            'by_method' => array_map(fn ($r) => [
                'payment_method' => $r->payment_method,
                'amount' => (float) $r->amount,
                'payments' => (int) $r->payments,
            ], $byMethod),
            'payments' => array_map(function ($p) {
                $p->amount = (float) $p->amount;

                return $p;
            }, $payments),
        ]);
    }
}
