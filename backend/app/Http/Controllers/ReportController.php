<?php

namespace App\Http\Controllers;

use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Module 9 - Dashboard and reports (read only). Every figure is an aggregate query (COUNT / SUM / AVG with
 * GROUP BY, HAVING and sub-queries) that runs in the database; the browser only draws the result.
 * Tables used: booking, booking_seat, payment, food_order, order_detail, food_item, promotion, showtime,
 *              screen, seat, cinema, movie, user_account.
 *
 *  GET /api/reports/dashboard            today's numbers, last 7 days, top lists and today's shows (all staff)
 *  GET /api/reports/summary?days=30      the full report; days=0 means all time (admin, manager)
 *
 * An administrator sees every cinema; managers and box-office staff only the cinema they work in.
 * Money rules: revenue = SUCCESS payments - SUCCESS refunds (by the date of the payment). Tickets and food
 * count CONFIRMED bookings only (by the date of the booking).
 */
class ReportController extends Controller
{
    /* ------------------------------------------------------------ GET /api/reports/dashboard */
    public function dashboard(Request $request): JsonResponse
    {
        $me = $request->attributes->get('auth_user');
        $cinema = $this->cinemaOf($me);
        [$cinemaSql, $cinemaParams] = $this->cinemaFilter($cinema);
        $now = Carbon::now();
        $since30 = $now->copy()->subDays(29)->startOfDay()->format('Y-m-d H:i:s');

        // upcoming confirmed bookings (the show has not started)
        $upcoming = (int) DB::selectOne(
            "SELECT COUNT(*) AS n FROM booking b
               JOIN showtime s ON s.showtime_id = b.showtime_id JOIN screen sc ON sc.screen_id = s.screen_id
              WHERE b.booking_status = 'CONFIRMED' AND s.start_time > ? $cinemaSql",
            [$now->format('Y-m-d H:i:s'), ...$cinemaParams]
        )->n;

        // average occupancy of the shows on sale in the next 48 hours (taken seats / seats of the screen)
        $avg = DB::selectOne(
            "SELECT AVG(x.pct) AS pct FROM (
                SELECT 100 * (SELECT COUNT(*) FROM booking_seat bs WHERE bs.showtime_id = s.showtime_id AND bs.seat_status IN ('HELD', 'CONFIRMED'))
                           / NULLIF((SELECT COUNT(*) FROM seat se WHERE se.screen_id = s.screen_id AND se.seat_status = 'ACTIVE'), 0) AS pct
                  FROM showtime s JOIN screen sc ON sc.screen_id = s.screen_id
                 WHERE s.show_status = 'ON_SALE' AND s.start_time > ? AND s.start_time < ? $cinemaSql
             ) x",
            [$now->format('Y-m-d H:i:s'), $now->copy()->addHours(48)->format('Y-m-d H:i:s'), ...$cinemaParams]
        )->pct;

        $cinemaRevenue = null;
        if (! $cinema) {
            $cinemaRevenue = array_map(fn ($r) => ['label' => $r->cinema_name, 'value' => (float) $r->value], DB::select(
                "SELECT c.cinema_name, SUM(CASE WHEN p.payment_type = 'PAYMENT' THEN p.amount ELSE -p.amount END) AS value
                   FROM payment p JOIN booking b ON b.booking_id = p.booking_id
                   JOIN showtime s ON s.showtime_id = b.showtime_id JOIN screen sc ON sc.screen_id = s.screen_id
                   JOIN cinema c ON c.cinema_id = sc.cinema_id
                  WHERE p.payment_status = 'SUCCESS' AND p.created_at >= ?
                  GROUP BY c.cinema_id, c.cinema_name ORDER BY value DESC",
                [$since30]
            ));
        }

        $recent = DB::select(
            "SELECT b.booking_id, b.booking_reference, b.total_amount, b.booking_status, b.booking_time, m.title AS movie_title
               FROM booking b JOIN showtime s ON s.showtime_id = b.showtime_id JOIN screen sc ON sc.screen_id = s.screen_id
               JOIN movie m ON m.movie_id = s.movie_id
              WHERE 1 = 1 $cinemaSql
              ORDER BY b.booking_time DESC, b.booking_id DESC LIMIT 7",
            $cinemaParams
        );
        foreach ($recent as $r) {
            $r->total_amount = (float) $r->total_amount;
        }

        $todays = DB::select(
            "SELECT s.showtime_id, s.movie_id, s.screen_id, s.start_time, s.end_time, s.show_status, m.title AS movie_title,
                    sc.screen_name, c.cinema_id, c.cinema_name,
                    (SELECT COUNT(*) FROM seat se WHERE se.screen_id = s.screen_id AND se.seat_status = 'ACTIVE') AS capacity,
                    (SELECT COUNT(*) FROM booking_seat bs WHERE bs.showtime_id = s.showtime_id AND bs.seat_status IN ('HELD', 'CONFIRMED')) AS taken
               FROM showtime s JOIN screen sc ON sc.screen_id = s.screen_id JOIN cinema c ON c.cinema_id = sc.cinema_id
               JOIN movie m ON m.movie_id = s.movie_id
              WHERE DATE(s.start_time) = ? AND s.show_status <> 'CANCELLED' $cinemaSql
              ORDER BY s.start_time, s.showtime_id",
            [$now->format('Y-m-d'), ...$cinemaParams]
        );
        foreach ($todays as $s) {
            $s->capacity = (int) $s->capacity;
            $s->taken = (int) $s->taken;
            $s->pct = $s->capacity ? (int) round(100 * $s->taken / $s->capacity) : 0;
        }

        return response()->json([
            'revenue_by_day' => $this->revenueByDay(7, $cinema),
            'upcoming_bookings' => $upcoming,
            'avg_occupancy_48h' => (int) round((float) $avg),
            'payment_split' => $this->paymentSplit($since30, $cinema),
            'top_movies' => array_slice($this->ticketsByMovie($since30, $cinema), 0, 5),
            'revenue_by_cinema' => $cinemaRevenue,                                   // administrators only
            'food_sales' => $cinema ? array_slice($this->foodSales($since30, $cinema), 0, 5) : null, // managers / box office
            'recent_bookings' => $recent,
            'todays_shows' => $todays,
        ]);
    }

    /* ------------------------------------------------------------- GET /api/reports/summary */
    public function summary(Request $request): JsonResponse
    {
        $me = $request->attributes->get('auth_user');
        $cinema = $this->cinemaOf($me);
        $days = max(0, min(3650, (int) $request->query('days', 30)));
        $since = $days > 0 ? Carbon::now()->subDays($days - 1)->startOfDay()->format('Y-m-d H:i:s') : null;
        [$cinemaSql, $cinemaParams] = $this->cinemaFilter($cinema);

        // money (by payment date)
        $paySince = $since ? ' AND p.created_at >= ?' : '';
        $t = DB::selectOne(
            "SELECT COALESCE(SUM(CASE WHEN p.payment_type = 'PAYMENT' AND p.payment_status = 'SUCCESS' THEN p.amount END), 0) AS gross,
                    COALESCE(SUM(CASE WHEN p.payment_type = 'REFUND'  AND p.payment_status = 'SUCCESS' THEN p.amount END), 0) AS refunds,
                    COALESCE(SUM(CASE WHEN p.payment_status = 'FAILED' THEN 1 ELSE 0 END), 0) AS failed,
                    COALESCE(SUM(CASE WHEN p.payment_type = 'PAYMENT' AND p.payment_status = 'SUCCESS' THEN 1 ELSE 0 END), 0) AS payments
               FROM payment p JOIN booking b ON b.booking_id = p.booking_id
               JOIN showtime s ON s.showtime_id = b.showtime_id JOIN screen sc ON sc.screen_id = s.screen_id
              WHERE 1 = 1 $paySince $cinemaSql",
            [...($since ? [$since] : []), ...$cinemaParams]
        );

        // tickets sold (by booking date)
        $bookSince = $since ? ' AND b.booking_time >= ?' : '';
        $tickets = (int) DB::selectOne(
            "SELECT COUNT(*) AS n FROM booking_seat bs JOIN booking b ON b.booking_id = bs.booking_id
               JOIN showtime s ON s.showtime_id = b.showtime_id JOIN screen sc ON sc.screen_id = s.screen_id
              WHERE b.booking_status = 'CONFIRMED' AND bs.seat_status = 'CONFIRMED' $bookSince $cinemaSql",
            [...($since ? [$since] : []), ...$cinemaParams]
        )->n;

        // customers who spent more than the average customer: HAVING with a sub-query
        $custWhere = "b.booking_status = 'CONFIRMED' AND b.user_id IS NOT NULL $bookSince $cinemaSql";
        $custParams = [...($since ? [$since] : []), ...$cinemaParams];
        $customers = DB::select(
            "SELECT u.user_id, u.full_name, COUNT(*) AS bookings, SUM(b.total_amount) AS spent
               FROM booking b JOIN user_account u ON u.user_id = b.user_id
               JOIN showtime s ON s.showtime_id = b.showtime_id JOIN screen sc ON sc.screen_id = s.screen_id
              WHERE $custWhere
              GROUP BY u.user_id, u.full_name
             HAVING SUM(b.total_amount) >= (
                    SELECT AVG(t.spent) FROM (
                        SELECT SUM(b.total_amount) AS spent
                          FROM booking b JOIN showtime s ON s.showtime_id = b.showtime_id JOIN screen sc ON sc.screen_id = s.screen_id
                         WHERE $custWhere
                         GROUP BY b.user_id) t)
             ORDER BY spent DESC, u.user_id LIMIT 10",
            [...$custParams, ...$custParams]
        );
        $average = (float) (DB::selectOne(
            "SELECT AVG(t.spent) AS average FROM (
                SELECT SUM(b.total_amount) AS spent
                  FROM booking b JOIN showtime s ON s.showtime_id = b.showtime_id JOIN screen sc ON sc.screen_id = s.screen_id
                 WHERE $custWhere GROUP BY b.user_id) t",
            $custParams
        )->average ?? 0);

        // average occupancy by start time (shows that already started or start within 2 days)
        $slotSince = $since ? ' AND s.start_time >= ?' : '';
        $slots = DB::select(
            "SELECT x.slot, AVG(x.pct) AS pct FROM (
                SELECT TIME_FORMAT(s.start_time, '%H:%i') AS slot,
                       100 * (SELECT COUNT(*) FROM booking_seat bs WHERE bs.showtime_id = s.showtime_id AND bs.seat_status IN ('HELD', 'CONFIRMED'))
                           / NULLIF((SELECT COUNT(*) FROM seat se WHERE se.screen_id = s.screen_id AND se.seat_status = 'ACTIVE'), 0) AS pct
                  FROM showtime s JOIN screen sc ON sc.screen_id = s.screen_id
                 WHERE s.show_status NOT IN ('CANCELLED', 'DRAFT') AND s.start_time <= ? $slotSince $cinemaSql
             ) x GROUP BY x.slot ORDER BY x.slot",
            [Carbon::now()->addDays(2)->format('Y-m-d H:i:s'), ...($since ? [$since] : []), ...$cinemaParams]
        );

        $revenueByCinema = null;
        if (! $cinema) {
            $revenueByCinema = array_map(fn ($r) => ['label' => $r->cinema_name, 'value' => (float) $r->value], DB::select(
                "SELECT c.cinema_name, SUM(CASE WHEN p.payment_type = 'PAYMENT' THEN p.amount ELSE -p.amount END) AS value
                   FROM payment p JOIN booking b ON b.booking_id = p.booking_id
                   JOIN showtime s ON s.showtime_id = b.showtime_id JOIN screen sc ON sc.screen_id = s.screen_id
                   JOIN cinema c ON c.cinema_id = sc.cinema_id
                  WHERE p.payment_status = 'SUCCESS' $paySince
                  GROUP BY c.cinema_id, c.cinema_name ORDER BY value DESC",
                $since ? [$since] : []
            ));
        }

        // every promo code with its redemptions (confirmed bookings, all time)
        $promoCinema = $cinema ? ' AND sc.cinema_id = ?' : '';
        $promos = DB::select(
            "SELECT p.promotion_id, p.promo_code, COUNT(b.booking_id) AS uses, COALESCE(SUM(b.discount_amount), 0) AS discount
               FROM promotion p
               LEFT JOIN (SELECT b.booking_id, b.promotion_id, b.discount_amount FROM booking b
                            JOIN showtime s ON s.showtime_id = b.showtime_id JOIN screen sc ON sc.screen_id = s.screen_id
                           WHERE b.booking_status = 'CONFIRMED' $promoCinema) b ON b.promotion_id = p.promotion_id
              GROUP BY p.promotion_id, p.promo_code ORDER BY uses DESC, p.promotion_id",
            $cinema ? [$cinema] : []
        );

        $food = $this->foodSales($since, $cinema);
        $gross = (float) $t->gross;
        $refunds = (float) $t->refunds;

        return response()->json([
            'days' => $days,
            'payments' => [
                'gross' => $gross, 'refunds' => $refunds, 'net' => $gross - $refunds,
                'failed' => (int) $t->failed, 'count' => (int) $t->payments,
            ],
            'tickets_sold' => $tickets,
            'food_sales' => $food,
            'food_revenue' => array_sum(array_column($food, 'revenue')),
            'tickets_by_movie' => $this->ticketsByMovie($since, $cinema),
            'payment_split' => $this->paymentSplit($since, $cinema),
            'top_customers' => [
                'average' => $average,
                'customers' => array_map(fn ($c) => [
                    'user_id' => (int) $c->user_id, 'label' => $c->full_name, 'bookings' => (int) $c->bookings, 'value' => (float) $c->spent,
                ], $customers),
            ],
            'revenue_by_day' => $this->revenueByDay($days > 0 ? min($days, 30) : 30, $cinema),
            'occupancy_by_slot' => array_map(fn ($r) => ['label' => $r->slot, 'value' => (int) round((float) $r->pct)], $slots),
            'revenue_by_cinema' => $revenueByCinema, // administrators only
            'promotions' => array_map(fn ($p) => [
                'promotion_id' => (int) $p->promotion_id, 'promo_code' => $p->promo_code, 'uses' => (int) $p->uses, 'discount' => (float) $p->discount,
            ], $promos),
        ]);
    }

    /* ------------------------------------------------------------------------- shared queries */

    /** The cinema a user is limited to (null = every cinema, for administrators). */
    private function cinemaOf(object $me): ?int
    {
        return $me->role === 'ADMIN' ? null : (int) $me->cinema_id;
    }

    /** @return array{0: string, 1: array} SQL for "only this cinema" (needs the alias sc = screen) and its parameters */
    private function cinemaFilter(?int $cinema): array
    {
        return $cinema ? [' AND sc.cinema_id = ?', [$cinema]] : ['', []];
    }

    /** Net revenue and tickets for each of the last $days days (days without sales are 0). */
    private function revenueByDay(int $days, ?int $cinema): array
    {
        [$cinemaSql, $cinemaParams] = $this->cinemaFilter($cinema);
        $from = Carbon::now()->subDays($days - 1)->startOfDay();
        $stamp = $from->format('Y-m-d H:i:s');

        $money = DB::select(
            "SELECT DATE(p.created_at) AS d, SUM(CASE WHEN p.payment_type = 'PAYMENT' THEN p.amount ELSE -p.amount END) AS value
               FROM payment p JOIN booking b ON b.booking_id = p.booking_id
               JOIN showtime s ON s.showtime_id = b.showtime_id JOIN screen sc ON sc.screen_id = s.screen_id
              WHERE p.payment_status = 'SUCCESS' AND p.created_at >= ? $cinemaSql
              GROUP BY DATE(p.created_at)",
            [$stamp, ...$cinemaParams]
        );
        $seats = DB::select(
            "SELECT DATE(b.booking_time) AS d, COUNT(*) AS n
               FROM booking_seat bs JOIN booking b ON b.booking_id = bs.booking_id
               JOIN showtime s ON s.showtime_id = b.showtime_id JOIN screen sc ON sc.screen_id = s.screen_id
              WHERE b.booking_status = 'CONFIRMED' AND bs.seat_status = 'CONFIRMED' AND b.booking_time >= ? $cinemaSql
              GROUP BY DATE(b.booking_time)",
            [$stamp, ...$cinemaParams]
        );
        $value = array_column(array_map(fn ($r) => (array) $r, $money), 'value', 'd');
        $count = array_column(array_map(fn ($r) => (array) $r, $seats), 'n', 'd');

        $out = [];
        for ($i = 0; $i < $days; $i++) {
            $d = $from->copy()->addDays($i)->format('Y-m-d');
            $out[] = ['date' => $d, 'value' => (float) ($value[$d] ?? 0), 'tickets' => (int) ($count[$d] ?? 0)];
        }

        return $out;
    }

    /** Collected money per payment method (successful payments only). */
    private function paymentSplit(?string $since, ?int $cinema): array
    {
        [$cinemaSql, $cinemaParams] = $this->cinemaFilter($cinema);
        $rows = DB::select(
            "SELECT p.payment_method AS label, SUM(p.amount) AS value
               FROM payment p JOIN booking b ON b.booking_id = p.booking_id
               JOIN showtime s ON s.showtime_id = b.showtime_id JOIN screen sc ON sc.screen_id = s.screen_id
              WHERE p.payment_type = 'PAYMENT' AND p.payment_status = 'SUCCESS' ".($since ? 'AND p.created_at >= ? ' : '')."$cinemaSql
              GROUP BY p.payment_method ORDER BY value DESC",
            [...($since ? [$since] : []), ...$cinemaParams]
        );

        return array_map(fn ($r) => ['label' => $r->label, 'value' => (float) $r->value], $rows);
    }

    /** Tickets sold per movie (confirmed seats of confirmed bookings). */
    private function ticketsByMovie(?string $since, ?int $cinema): array
    {
        [$cinemaSql, $cinemaParams] = $this->cinemaFilter($cinema);
        $rows = DB::select(
            "SELECT m.title AS label, COUNT(*) AS value
               FROM booking_seat bs JOIN booking b ON b.booking_id = bs.booking_id
               JOIN showtime s ON s.showtime_id = b.showtime_id JOIN screen sc ON sc.screen_id = s.screen_id
               JOIN movie m ON m.movie_id = s.movie_id
              WHERE b.booking_status = 'CONFIRMED' AND bs.seat_status = 'CONFIRMED' ".($since ? 'AND b.booking_time >= ? ' : '')."$cinemaSql
              GROUP BY m.movie_id, m.title ORDER BY value DESC, m.title",
            [...($since ? [$since] : []), ...$cinemaParams]
        );

        return array_map(fn ($r) => ['label' => $r->label, 'value' => (int) $r->value], $rows);
    }

    /** Units and revenue per food item (orders that were not cancelled, confirmed bookings only). */
    private function foodSales(?string $since, ?int $cinema): array
    {
        [$cinemaSql, $cinemaParams] = $this->cinemaFilter($cinema);
        $rows = DB::select(
            "SELECT f.item_name AS label, SUM(d.quantity) AS value, SUM(d.line_total) AS revenue
               FROM order_detail d JOIN food_order o ON o.food_order_id = d.food_order_id
               JOIN food_item f ON f.food_item_id = d.food_item_id
               JOIN booking b ON b.booking_id = o.booking_id
               JOIN showtime s ON s.showtime_id = b.showtime_id JOIN screen sc ON sc.screen_id = s.screen_id
              WHERE o.order_status <> 'CANCELLED' AND b.booking_status = 'CONFIRMED' ".($since ? 'AND b.booking_time >= ? ' : '')."$cinemaSql
              GROUP BY f.food_item_id, f.item_name ORDER BY value DESC, f.item_name",
            [...($since ? [$since] : []), ...$cinemaParams]
        );

        return array_map(fn ($r) => ['label' => $r->label, 'value' => (int) $r->value, 'revenue' => (float) $r->revenue], $rows);
    }
}
