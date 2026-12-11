<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\BookingHelpers;
use App\Http\Controllers\Concerns\LogsAudit;
use App\Support\ShowtimeScheduler;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Module 4 - Showtimes and pricing.
 * Tables used: showtime, showtime_price (+ movie, screen, seat_category for checks, audit_log).
 *
 *  Public ........ GET  /api/showtimes
 *  Admin/Manager . POST /api/showtimes      PUT /api/showtimes/{id}      POST /api/showtimes/{id}/cancel
 *  A manager can only schedule on screens of their own cinema.
 */
class ShowtimeController extends Controller
{
    use BookingHelpers; // cancelling a show cancels and refunds its bookings
    use LogsAudit;

    /* ------------------------------------------------------------- GET /api/showtimes */
    /** Shows of the last 35 days and everything ahead, with their seat-category prices. */
    public function index(): JsonResponse
    {
        ShowtimeScheduler::ensureUpcoming(6); // demo: the standard timetable is created on demand
        $now = Carbon::now()->format('Y-m-d H:i:s');
        DB::update("UPDATE showtime SET show_status = 'COMPLETED' WHERE show_status = 'ON_SALE' AND end_time < ?", [$now]);

        $since = Carbon::now()->subDays(35)->format('Y-m-d H:i:s');
        $showtimes = DB::select(
            'SELECT showtime_id, movie_id, screen_id, start_time, end_time, audio_language, subtitle_language,
                    base_price, show_status, created_by
               FROM showtime WHERE start_time >= ?
              ORDER BY start_time, showtime_id',
            [$since]
        );
        $prices = DB::select(
            'SELECT p.showtime_id, p.seat_category_id, p.price
               FROM showtime_price p JOIN showtime s ON s.showtime_id = p.showtime_id
              WHERE s.start_time >= ?',
            [$since]
        );

        // how many seats are held or sold per show (the lists show "x seats left" without loading every seat)
        $this->expireHolds();
        $taken = [];
        foreach (DB::select(
            "SELECT bs.showtime_id, COUNT(*) AS n
               FROM booking_seat bs JOIN showtime s ON s.showtime_id = bs.showtime_id
              WHERE bs.seat_status IN ('HELD', 'CONFIRMED') AND s.start_time >= ?
              GROUP BY bs.showtime_id",
            [$since]
        ) as $row) {
            $taken[(int) $row->showtime_id] = (int) $row->n;
        }
        foreach ($showtimes as $show) {
            $show->taken_seats = $taken[(int) $show->showtime_id] ?? 0;
        }

        return response()->json(['showtimes' => $showtimes, 'prices' => $prices]);
    }

    /* ----------------------------------------------------------------- POST /api/showtimes */
    public function store(Request $request): JsonResponse
    {
        $me = $request->attributes->get('auth_user');
        $data = $request->validate([
            'movie_id' => ['required', 'integer'],
            'screen_id' => ['required', 'integer'],
            'start_time' => ['required', 'date_format:Y-m-d H:i:s'],
            'audio_language' => ['required', 'string', 'max:30'],
            'subtitle_language' => ['nullable', 'string', 'max:30'],
            'base_price' => ['required', 'numeric', 'min:0', 'max:99999'],
            'prices' => ['nullable', 'array'],
            'prices.*' => ['numeric', 'min:0', 'max:99999'],
        ]);

        $movie = DB::selectOne('SELECT movie_id, title, duration_minutes, movie_status FROM movie WHERE movie_id = ?', [$data['movie_id']]);
        if (! $movie) {
            return $this->fieldError('movie_id', 'Choose a movie.');
        }
        if ($movie->movie_status !== 'NOW_SHOWING') {
            return $this->fieldError('movie_id', 'Only movies that are Now Showing can be scheduled.');
        }
        $screen = DB::selectOne('SELECT screen_id, cinema_id, screen_status FROM screen WHERE screen_id = ?', [$data['screen_id']]);
        if (! $screen) {
            return $this->fieldError('screen_id', 'Choose a screen.');
        }
        if ($forbidden = $this->checkBranch($me, (int) $screen->cinema_id)) {
            return $forbidden;
        }
        if ($screen->screen_status !== 'ACTIVE') {
            return $this->fieldError('screen_id', 'This screen is not active.');
        }

        $start = Carbon::createFromFormat('Y-m-d H:i:s', $data['start_time']);
        if ($start->lt(Carbon::now())) {
            return $this->fieldError('start_time', 'Start time must be in the future.');
        }
        $end = $start->copy()->addMinutes($movie->duration_minutes + ShowtimeScheduler::BREAK_MINUTES);
        $base = round((float) $data['base_price'], 2);
        $categories = DB::select('SELECT seat_category_id, price_multiplier FROM seat_category ORDER BY seat_category_id');

        DB::beginTransaction();
        try {
            // Lock the screen so two people cannot schedule overlapping shows at the same moment.
            DB::selectOne('SELECT screen_id FROM screen WHERE screen_id = ? FOR UPDATE', [$screen->screen_id]);
            // The table allows one row per screen and start time, even for a cancelled show (history is kept).
            $sameStart = DB::selectOne(
                'SELECT showtime_id FROM showtime WHERE screen_id = ? AND start_time = ?',
                [$screen->screen_id, $start->format('Y-m-d H:i:s')]
            );
            if ($sameStart && ! $this->findOverlap((int) $screen->screen_id, $start, $end, 0)) {
                DB::rollBack();

                return $this->fieldError('start_time', sprintf('Show #%d (cancelled) already used this start time on this screen. Choose a different time.', $sameStart->showtime_id));
            }
            if ($clash = $this->findOverlap((int) $screen->screen_id, $start, $end, 0)) {
                DB::rollBack();
                $msg = sprintf('Overlaps show #%d on this screen (%s – %s).', $clash->showtime_id, substr($clash->start_time, 11, 5), substr($clash->end_time, 11, 5));

                return $this->fieldError('start_time', $msg);
            }

            DB::insert(
                'INSERT INTO showtime (movie_id, screen_id, start_time, end_time, audio_language, subtitle_language, base_price, show_status, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, \'ON_SALE\', ?)',
                [
                    $movie->movie_id, $screen->screen_id, $start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s'),
                    trim($data['audio_language']), ($data['subtitle_language'] ?? null) ?: null, $base, $me->user_id,
                ]
            );
            $id = (int) DB::getPdo()->lastInsertId();
            foreach ($categories as $category) {
                $price = $data['prices'][$category->seat_category_id] ?? null;
                DB::insert(
                    'INSERT INTO showtime_price (showtime_id, seat_category_id, price) VALUES (?, ?, ?)',
                    [$id, $category->seat_category_id, $price !== null ? round((float) $price, 2) : ShowtimeScheduler::roundPrice($base * (float) $category->price_multiplier)]
                );
            }
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        $this->audit($request, $me->user_id, 'CREATE', 'showtime', $id, null, [
            'movie_id' => $movie->movie_id, 'screen_id' => $screen->screen_id, 'start_time' => $start->format('Y-m-d H:i:s'),
        ]);

        return response()->json($this->payload($id), 201);
    }

    /* -------------------------------------------------------------- PUT /api/showtimes/{id} */
    /** Status (On sale / Draft) and prices. New prices only affect future bookings: tickets keep their price. */
    public function update(Request $request, int $id): JsonResponse
    {
        $me = $request->attributes->get('auth_user');
        $show = $this->findShow($id);
        if (! $show) {
            return response()->json(['message' => 'Showtime not found.'], 404);
        }
        if ($forbidden = $this->checkBranch($me, (int) $show->cinema_id)) {
            return $forbidden;
        }
        if ($show->show_status === 'CANCELLED' || $show->end_time < Carbon::now()->format('Y-m-d H:i:s')) {
            return response()->json(['message' => 'A finished or cancelled show can no longer be changed.'], 409);
        }

        $data = $request->validate([
            'show_status' => ['required', Rule::in(['ON_SALE', 'DRAFT'])],
            'base_price' => ['required', 'numeric', 'min:0', 'max:99999'],
            'prices' => ['required', 'array'],
            'prices.*' => ['numeric', 'min:0', 'max:99999'],
        ]);

        $before = $this->priceMapOf($id);
        DB::beginTransaction();
        try {
            DB::update(
                'UPDATE showtime SET show_status = ?, base_price = ? WHERE showtime_id = ?',
                [$data['show_status'], round((float) $data['base_price'], 2), $id]
            );
            foreach ($data['prices'] as $categoryId => $price) {
                DB::update(
                    'UPDATE showtime_price SET price = ? WHERE showtime_id = ? AND seat_category_id = ?',
                    [round((float) $price, 2), $id, (int) $categoryId]
                );
            }
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        $this->audit(
            $request, $me->user_id, 'UPDATE', 'showtime', $id,
            ['show_status' => $show->show_status, 'base_price' => (float) $show->base_price, 'prices' => $before],
            ['show_status' => $data['show_status'], 'base_price' => (float) $data['base_price'], 'prices' => $this->priceMapOf($id)]
        );

        return response()->json($this->payload($id));
    }

    /* --------------------------------------------------- POST /api/showtimes/{id}/cancel */
    public function cancel(Request $request, int $id): JsonResponse
    {
        $me = $request->attributes->get('auth_user');
        $show = $this->findShow($id);
        if (! $show) {
            return response()->json(['message' => 'Showtime not found.'], 404);
        }
        if ($forbidden = $this->checkBranch($me, (int) $show->cinema_id)) {
            return $forbidden;
        }
        if ($show->show_status === 'CANCELLED') {
            return response()->json(['message' => 'This show is already cancelled.'], 409);
        }

        // Every active booking on the show is cancelled and fully refunded, together with the status change.
        $refunded = DB::transaction(function () use ($id, $me) {
            DB::update("UPDATE showtime SET show_status = 'CANCELLED' WHERE showtime_id = ?", [$id]);
            $bookings = DB::select(
                "SELECT * FROM booking WHERE showtime_id = ? AND booking_status IN ('CONFIRMED', 'PENDING') FOR UPDATE",
                [$id]
            );
            foreach ($bookings as $booking) {
                $this->cancelRows($booking, (int) $me->user_id);
            }

            return count($bookings);
        });
        $this->audit($request, $me->user_id, 'CANCEL', 'showtime', $id, ['show_status' => $show->show_status], ['show_status' => 'CANCELLED', 'bookings_refunded' => $refunded]);

        return response()->json(['showtime_id' => $id, 'show_status' => 'CANCELLED', 'bookings_refunded' => $refunded]);
    }

    /* ------------------------------------------------------------------------- helpers */

    /** A branch manager may only manage shows of their own cinema. Returns an error response or null. */
    private function checkBranch(object $user, int $cinemaId): ?JsonResponse
    {
        if ($user->role === 'MANAGER' && (int) $user->cinema_id !== $cinemaId) {
            return response()->json(['message' => 'You can only manage shows of your own cinema.'], 403);
        }

        return null;
    }

    private function findOverlap(int $screenId, Carbon $start, Carbon $end, int $ignoreId): ?object
    {
        return DB::selectOne(
            "SELECT showtime_id, start_time, end_time FROM showtime
              WHERE screen_id = ? AND show_status <> 'CANCELLED' AND showtime_id <> ?
                AND start_time < ? AND end_time > ?
              LIMIT 1",
            [$screenId, $ignoreId, $end->format('Y-m-d H:i:s'), $start->format('Y-m-d H:i:s')]
        );
    }

    private function findShow(int $id): ?object
    {
        return DB::selectOne(
            'SELECT s.showtime_id, s.movie_id, s.screen_id, s.start_time, s.end_time, s.audio_language, s.subtitle_language,
                    s.base_price, s.show_status, s.created_by, sc.cinema_id
               FROM showtime s JOIN screen sc ON sc.screen_id = s.screen_id
              WHERE s.showtime_id = ?',
            [$id]
        );
    }

    /** @return array<int, float> seat_category_id => price */
    private function priceMapOf(int $id): array
    {
        $map = [];
        foreach (DB::select('SELECT seat_category_id, price FROM showtime_price WHERE showtime_id = ?', [$id]) as $p) {
            $map[(int) $p->seat_category_id] = (float) $p->price;
        }

        return $map;
    }

    private function payload(int $id): array
    {
        $show = DB::selectOne(
            'SELECT showtime_id, movie_id, screen_id, start_time, end_time, audio_language, subtitle_language,
                    base_price, show_status, created_by
               FROM showtime WHERE showtime_id = ?',
            [$id]
        );

        return [
            'showtime' => $show,
            'prices' => DB::select('SELECT showtime_id, seat_category_id, price FROM showtime_price WHERE showtime_id = ?', [$id]),
        ];
    }

    private function fieldError(string $field, string $message): JsonResponse
    {
        return response()->json(['message' => $message, 'errors' => [$field => [$message]]], 422);
    }
}
