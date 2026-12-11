<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\BookingHelpers;
use App\Http\Controllers\Concerns\LogsAudit;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Module 6 - Ticket lookup and check-in at the cinema entrance (staff only).
 * Tables used: ticket, booking_seat, booking, showtime (+ audit_log).
 *
 *  GET  /api/tickets/{code}       what the scanner shows for a ticket code
 *  POST /api/tickets/check-in     mark the ticket USED (once, on the show day, for a confirmed booking)
 */
class TicketController extends Controller
{
    use BookingHelpers;
    use LogsAudit;

    /* ----------------------------------------------------------- GET /api/tickets/{code} */
    public function lookup(Request $request, string $code): JsonResponse
    {
        $ticket = $this->findTicket($code);
        if (! $ticket) {
            return response()->json(['message' => 'Ticket not found. Check the code and try again.'], 404);
        }
        $this->requireCinema($request, (int) $ticket->cinema_id);

        return response()->json($this->payload($ticket));
    }

    /* --------------------------------------------------------- POST /api/tickets/check-in */
    public function checkIn(Request $request): JsonResponse
    {
        $me = $request->attributes->get('auth_user');
        $data = $request->validate(['code' => ['required', 'string', 'max:40']]);

        $ticket = $this->findTicket($data['code']);
        if (! $ticket) {
            return response()->json(['message' => 'Ticket not found. Check the code and try again.'], 404);
        }
        $this->requireCinema($request, (int) $ticket->cinema_id);

        $seat = $ticket->row_label.$ticket->seat_number;
        if ($ticket->ticket_status === 'USED') {
            $this->fail("Ticket for seat $seat was already used at ".substr($ticket->checked_in_at, 11, 5).'.', 409);
        }
        if ($ticket->ticket_status === 'CANCELLED') {
            $this->fail("Ticket for seat $seat was cancelled and is not valid.", 409);
        }
        if ($ticket->booking_status !== 'CONFIRMED') {
            $this->fail('This booking is not confirmed.', 409);
        }
        $now = Carbon::now();
        if (substr($ticket->start_time, 0, 10) !== $now->format('Y-m-d')) {
            $this->fail('This ticket is for '.substr($ticket->start_time, 0, 10).', not today.', 409);
        }
        if (Carbon::parse($ticket->end_time)->lt($now)) {
            $this->fail('This show has already finished.', 409);
        }

        // The status check inside the UPDATE keeps two scanners from admitting the same ticket twice.
        $changed = DB::update(
            "UPDATE ticket SET ticket_status = 'USED', checked_in_at = ?, checked_in_by_user_id = ?
              WHERE ticket_id = ? AND ticket_status = 'VALID'",
            [$this->stamp($now), $me->user_id, $ticket->ticket_id]
        );
        if ($changed !== 1) {
            $this->fail("Ticket for seat $seat was already used.", 409);
        }
        $this->audit($request, $me->user_id, 'CHECK_IN', 'ticket', (int) $ticket->ticket_id, ['ticket_status' => 'VALID'], ['ticket_status' => 'USED']);

        return response()->json($this->payload($this->findTicket($data['code'])));
    }

    /* ------------------------------------------------------------------------- helpers */

    private function findTicket(string $code): ?object
    {
        $code = strtoupper(preg_replace('/\s+/', '', trim($code)));
        if ($code === '') {
            return null;
        }

        return DB::selectOne(
            'SELECT t.ticket_id, t.booking_seat_id, t.ticket_code, t.ticket_status, t.issued_at, t.checked_in_at, t.checked_in_by_user_id,
                    bs.booking_id, bs.seat_id, se.row_label, se.seat_number, b.booking_reference, b.booking_status,
                    s.showtime_id, s.movie_id, s.screen_id, s.start_time, s.end_time, sc.cinema_id
               FROM ticket t
               JOIN booking_seat bs ON bs.booking_seat_id = t.booking_seat_id
               JOIN seat se ON se.seat_id = bs.seat_id
               JOIN booking b ON b.booking_id = bs.booking_id
               JOIN showtime s ON s.showtime_id = b.showtime_id
               JOIN screen sc ON sc.screen_id = s.screen_id
              WHERE t.ticket_code = ?',
            [$code]
        );
    }

    private function payload(object $ticket): array
    {
        return ['ticket' => $ticket] + $this->bundleOf((int) $ticket->booking_id);
    }

    /** Staff may only handle tickets of their own cinema. */
    private function requireCinema(Request $request, int $cinemaId): void
    {
        if (! $this->staffMayAccess($request->attributes->get('auth_user'), $cinemaId)) {
            $this->fail('This ticket belongs to another cinema.', 403);
        }
    }
}
