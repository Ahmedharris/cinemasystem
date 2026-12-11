<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\LogsAudit;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Module 3 - Cinemas, screens and seats.
 * Tables used: cinema, screen, seat_category, seat (+ audit_log).
 *
 *  Public ... GET    /api/venues
 *  Admin .... POST   /api/cinemas        PUT /api/cinemas/{id}        DELETE /api/cinemas/{id}
 *             POST   /api/screens        PUT /api/screens/{id}        DELETE /api/screens/{id}
 *             PUT    /api/screens/{id}/seats          (save the seat layout)
 *             PUT    /api/seat-categories/{id}        (price multiplier)
 */
class VenueController extends Controller
{
    use LogsAudit;

    private const SCREEN_TYPES = ['STANDARD', '3D', 'IMAX', 'VIP'];
    private const SCREEN_STATUSES = ['ACTIVE', 'MAINTENANCE', 'CLOSED'];

    /* ----------------------------------------------------------------- GET /api/venues */
    /** Cinemas, screens, seat categories and every seat, in one round trip for the public pages. */
    public function venues(): JsonResponse
    {
        return response()->json([
            'cinemas' => DB::select(
                'SELECT cinema_id, cinema_name, city, address, contact_number, cinema_status
                   FROM cinema ORDER BY city, cinema_name'
            ),
            'screens' => DB::select(
                'SELECT screen_id, cinema_id, screen_name, screen_type, screen_status, rows_count, columns_count, total_seats
                   FROM screen ORDER BY cinema_id, screen_id'
            ),
            'seat_categories' => DB::select(
                'SELECT seat_category_id, category_name, price_multiplier FROM seat_category ORDER BY seat_category_id'
            ),
            'seats' => DB::select(
                'SELECT seat_id, screen_id, seat_category_id, row_label, seat_number, seat_status
                   FROM seat ORDER BY seat_id'
            ),
        ]);
    }

    /* ---------------------------------------------------------------- cinemas */

    public function storeCinema(Request $request): JsonResponse
    {
        $data = $this->validateCinema($request);
        if ($error = $this->checkCinemaName($data['city'], $data['cinema_name'], 0)) {
            return $error;
        }

        DB::insert(
            'INSERT INTO cinema (cinema_name, city, address, contact_number, cinema_status) VALUES (?, ?, ?, ?, ?)',
            [trim($data['cinema_name']), trim($data['city']), trim($data['address']), trim($data['contact_number']), $data['cinema_status']]
        );
        $id = (int) DB::getPdo()->lastInsertId();
        $created = $this->findCinema($id);
        $this->audit($request, $this->actorId($request), 'CREATE', 'cinema', $id, null, (array) $created);

        return response()->json(['cinema' => $created], 201);
    }

    public function updateCinema(Request $request, int $id): JsonResponse
    {
        $before = $this->findCinema($id);
        if (! $before) {
            return response()->json(['message' => 'Cinema not found.'], 404);
        }
        $data = $this->validateCinema($request);
        if ($error = $this->checkCinemaName($data['city'], $data['cinema_name'], $id)) {
            return $error;
        }

        DB::update(
            'UPDATE cinema SET cinema_name = ?, city = ?, address = ?, contact_number = ?, cinema_status = ? WHERE cinema_id = ?',
            [trim($data['cinema_name']), trim($data['city']), trim($data['address']), trim($data['contact_number']), $data['cinema_status'], $id]
        );
        $after = $this->findCinema($id);
        $this->audit($request, $this->actorId($request), 'UPDATE', 'cinema', $id, (array) $before, (array) $after);

        return response()->json(['cinema' => $after]);
    }

    public function destroyCinema(Request $request, int $id): JsonResponse
    {
        $cinema = $this->findCinema($id);
        if (! $cinema) {
            return response()->json(['message' => 'Cinema not found.'], 404);
        }
        try {
            DB::delete('DELETE FROM cinema WHERE cinema_id = ?', [$id]);
        } catch (QueryException $e) {
            if ($e->getCode() === '23000') { // screens or staff still belong to it
                return response()->json(['message' => 'This cinema still has screens or staff and cannot be deleted. Close it instead.'], 409);
            }
            throw $e;
        }
        $this->audit($request, $this->actorId($request), 'DELETE', 'cinema', $id, (array) $cinema, null);

        return response()->json(['message' => 'Cinema deleted.']);
    }

    /* ---------------------------------------------------------------- screens */

    public function storeScreen(Request $request): JsonResponse
    {
        $data = $request->validate([
            'cinema_id' => ['required', 'integer'],
            'screen_name' => ['required', 'string', 'min:1', 'max:60'],
            'screen_type' => ['required', Rule::in(self::SCREEN_TYPES)],
            'rows' => ['required', 'integer', 'between:3,16'],
            'cols' => ['required', 'integer', 'between:4,24'],
        ]);
        if (! $this->findCinema((int) $data['cinema_id'])) {
            return $this->fieldError('cinema_id', 'Choose a cinema.');
        }
        $name = trim($data['screen_name']);
        if ($this->screenNameTaken((int) $data['cinema_id'], $name, 0)) {
            return $this->fieldError('screen_name', 'A screen with this name already exists in this cinema.');
        }
        $rows = (int) $data['rows'];
        $cols = (int) $data['cols'];

        DB::beginTransaction();
        try {
            DB::insert(
                'INSERT INTO screen (cinema_id, screen_name, screen_type, screen_status, rows_count, columns_count, total_seats)
                 VALUES (?, ?, ?, \'ACTIVE\', ?, ?, ?)',
                [(int) $data['cinema_id'], $name, $data['screen_type'], $rows, $cols, $rows * $cols]
            );
            $id = (int) DB::getPdo()->lastInsertId();
            for ($r = 0; $r < $rows; $r++) {
                $label = chr(65 + $r);
                $category = self::categoryForRow($data['screen_type'], $r, $rows);
                for ($n = 1; $n <= $cols; $n++) {
                    DB::insert(
                        'INSERT INTO seat (screen_id, seat_category_id, row_label, seat_number, seat_status)
                         VALUES (?, ?, ?, ?, \'ACTIVE\')',
                        [$id, $category, $label, $n]
                    );
                }
            }
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        $created = $this->findScreen($id);
        $this->audit($request, $this->actorId($request), 'CREATE', 'screen', $id, null, ['screen_name' => $name, 'seats' => $rows * $cols]);

        return response()->json(['screen' => $created], 201);
    }

    public function updateScreen(Request $request, int $id): JsonResponse
    {
        $before = $this->findScreen($id);
        if (! $before) {
            return response()->json(['message' => 'Screen not found.'], 404);
        }
        $data = $request->validate([
            'screen_name' => ['required', 'string', 'min:1', 'max:60'],
            'screen_type' => ['required', Rule::in(self::SCREEN_TYPES)],
            'screen_status' => ['required', Rule::in(self::SCREEN_STATUSES)],
        ]);
        $name = trim($data['screen_name']);
        if ($this->screenNameTaken((int) $before->cinema_id, $name, $id)) {
            return $this->fieldError('screen_name', 'A screen with this name already exists in this cinema.');
        }

        DB::update(
            'UPDATE screen SET screen_name = ?, screen_type = ?, screen_status = ? WHERE screen_id = ?',
            [$name, $data['screen_type'], $data['screen_status'], $id]
        );
        $after = $this->findScreen($id);
        $this->audit(
            $request, $this->actorId($request), 'UPDATE', 'screen', $id,
            ['screen_name' => $before->screen_name, 'screen_type' => $before->screen_type, 'screen_status' => $before->screen_status],
            ['screen_name' => $after->screen_name, 'screen_type' => $after->screen_type, 'screen_status' => $after->screen_status]
        );

        return response()->json(['screen' => $after]);
    }

    public function destroyScreen(Request $request, int $id): JsonResponse
    {
        $screen = $this->findScreen($id);
        if (! $screen) {
            return response()->json(['message' => 'Screen not found.'], 404);
        }

        DB::beginTransaction();
        try {
            DB::delete('DELETE FROM seat WHERE screen_id = ?', [$id]);
            DB::delete('DELETE FROM screen WHERE screen_id = ?', [$id]);
            DB::commit();
        } catch (QueryException $e) {
            DB::rollBack();
            if ($e->getCode() === '23000') { // showtimes or booked seats still point here
                return response()->json(['message' => 'This screen has showtimes or bookings and cannot be deleted. Set it to Closed instead.'], 409);
            }
            throw $e;
        }
        $this->audit($request, $this->actorId($request), 'DELETE', 'screen', $id, ['screen_name' => $screen->screen_name], null);

        return response()->json(['message' => 'Screen deleted.']);
    }

    /* ------------------------------------------------------- PUT /api/screens/{id}/seats */
    /** Body: { "changes": { "<seat_id>": { "seat_category_id": 2, "seat_status": "ACTIVE" }, ... } } */
    public function saveSeatLayout(Request $request, int $id): JsonResponse
    {
        if (! $this->findScreen($id)) {
            return response()->json(['message' => 'Screen not found.'], 404);
        }
        $data = $request->validate([
            'changes' => ['required', 'array', 'min:1', 'max:1000'],
            'changes.*.seat_category_id' => ['required', 'integer'],
            'changes.*.seat_status' => ['required', Rule::in(['ACTIVE', 'BROKEN'])],
        ]);

        $categories = array_map(fn ($c) => (int) $c->seat_category_id, DB::select('SELECT seat_category_id FROM seat_category'));
        $own = array_map(fn ($s) => (int) $s->seat_id, DB::select('SELECT seat_id FROM seat WHERE screen_id = ?', [$id]));

        foreach ($data['changes'] as $seatId => $change) {
            if (! in_array((int) $seatId, $own, true)) {
                return response()->json(['message' => 'One of the seats does not belong to this screen.'], 422);
            }
            if (! in_array((int) $change['seat_category_id'], $categories, true)) {
                return response()->json(['message' => 'Unknown seat category.'], 422);
            }
        }

        DB::beginTransaction();
        try {
            foreach ($data['changes'] as $seatId => $change) {
                DB::update(
                    'UPDATE seat SET seat_category_id = ?, seat_status = ? WHERE seat_id = ? AND screen_id = ?',
                    [(int) $change['seat_category_id'], $change['seat_status'], (int) $seatId, $id]
                );
            }
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
        $this->audit($request, $this->actorId($request), 'UPDATE', 'seat', $id, null, ['screen_id' => $id, 'seats_changed' => count($data['changes'])]);

        return response()->json(['seats' => DB::select(
            'SELECT seat_id, screen_id, seat_category_id, row_label, seat_number, seat_status FROM seat WHERE screen_id = ? ORDER BY seat_id',
            [$id]
        )]);
    }

    /* -------------------------------------------------- PUT /api/seat-categories/{id} */
    public function updateSeatCategory(Request $request, int $id): JsonResponse
    {
        $before = DB::selectOne('SELECT seat_category_id, category_name, price_multiplier FROM seat_category WHERE seat_category_id = ?', [$id]);
        if (! $before) {
            return response()->json(['message' => 'Seat category not found.'], 404);
        }
        $data = $request->validate(['price_multiplier' => ['required', 'numeric', 'between:0.5,5']]);
        $value = round((float) $data['price_multiplier'], 2);

        DB::update('UPDATE seat_category SET price_multiplier = ? WHERE seat_category_id = ?', [$value, $id]);
        $this->audit(
            $request, $this->actorId($request), 'UPDATE', 'seat_category', $id,
            ['price_multiplier' => (float) $before->price_multiplier], ['price_multiplier' => $value]
        );

        return response()->json(['seat_category' => ['seat_category_id' => $id, 'category_name' => $before->category_name, 'price_multiplier' => $value]]);
    }

    /* ------------------------------------------------------------------------- helpers */

    /** Seat category for a row (1 Standard, 2 Premium, 3 VIP): back rows cost more, a VIP screen has no Standard seats. */
    public static function categoryForRow(string $screenType, int $rowIndex, int $rows): int
    {
        if ($screenType === 'VIP') {
            return $rowIndex < 2 ? 2 : 3;
        }
        $premiumRows = $rows >= 8 ? 3 : 2;
        if ($rowIndex >= $rows - 2) {
            return 3;
        }

        return $rowIndex >= $rows - 2 - $premiumRows ? 2 : 1;
    }

    private function actorId(Request $request): int
    {
        return $request->attributes->get('auth_user')->user_id;
    }

    private function validateCinema(Request $request): array
    {
        return $request->validate([
            'cinema_name' => ['required', 'string', 'min:2', 'max:120'],
            'city' => ['required', 'string', 'min:2', 'max:80'],
            'address' => ['required', 'string', 'min:3', 'max:255'],
            'contact_number' => ['required', 'string', 'min:3', 'max:30'],
            'cinema_status' => ['required', Rule::in(['ACTIVE', 'CLOSED'])],
        ]);
    }

    private function checkCinemaName(string $city, string $name, int $ignoreId): ?JsonResponse
    {
        $dup = DB::selectOne(
            'SELECT cinema_id FROM cinema WHERE LOWER(city) = LOWER(?) AND LOWER(cinema_name) = LOWER(?) AND cinema_id <> ?',
            [trim($city), trim($name), $ignoreId]
        );

        return $dup ? $this->fieldError('cinema_name', 'A cinema with this name already exists in this city.') : null;
    }

    private function screenNameTaken(int $cinemaId, string $name, int $ignoreId): bool
    {
        return (bool) DB::selectOne(
            'SELECT screen_id FROM screen WHERE cinema_id = ? AND LOWER(screen_name) = LOWER(?) AND screen_id <> ?',
            [$cinemaId, $name, $ignoreId]
        );
    }

    private function findCinema(int $id): ?object
    {
        return DB::selectOne(
            'SELECT cinema_id, cinema_name, city, address, contact_number, cinema_status FROM cinema WHERE cinema_id = ?',
            [$id]
        );
    }

    private function findScreen(int $id): ?object
    {
        return DB::selectOne(
            'SELECT screen_id, cinema_id, screen_name, screen_type, screen_status, rows_count, columns_count, total_seats
               FROM screen WHERE screen_id = ?',
            [$id]
        );
    }

    private function fieldError(string $field, string $message): JsonResponse
    {
        return response()->json(['message' => $message, 'errors' => [$field => [$message]]], 422);
    }
}
