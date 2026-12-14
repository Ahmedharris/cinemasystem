/* Module 6 - bookings through the Laravel API.
   Every call returns the server's answer and copies the changed bookings into the local tables (syncBookings),
   so the pages keep reading them with q.booking / q.bookingFull. Nothing is decided in the browser:
   seat conflicts, prices, promo rules, payments, refunds and check-in are all checked by the server. */
import { api } from './api';
import { getToken } from './token';
import { auth, syncBookings, purgeBookings, setTakenSeats, q } from './db';
import { loadFood } from './catalogue';

/** Bumped by every change, so a slow list refresh that started earlier cannot overwrite a newer result. */
let epoch = 0;

async function change(call) {
  const res = await call();
  if (res && res.bookings) syncBookings(res);
  epoch += 1;
  return res;
}

/* ---------------------------------------------------------------- lists */

/** The bookings of the signed-in user: a customer's own, or the list of the staff member's cinema. Silent when offline. */
export async function loadBookings() {
  const me = getToken() ? auth.current() : null;
  if (!me) { purgeBookings(); return false; }
  const started = epoch;
  try {
    const bundle = await api.get(me.role === 'CUSTOMER' ? '/bookings/mine' : '/bookings');
    if (started === epoch) syncBookings(bundle, { replaceAll: true });
    return true;
  } catch {
    return false;
  }
}

/** One booking (for example when a link is opened on a new device). */
export async function loadBooking(id) {
  try { syncBookings(await api.get(`/bookings/${id}`)); return true; } catch { return false; }
}

/** Seats of a show that cannot be picked right now. Silent when offline. */
export async function loadTakenSeats(showId) {
  try { setTakenSeats(showId, (await api.get(`/showtimes/${showId}/taken-seats`)).taken); return true; } catch { return false; }
}

/* ------------------------------------------------------------ customer */

/** Step 1: hold the seats for 10 minutes. Returns the new booking row. */
export const holdSeats = (showtimeId, seatIds) => change(() => api.post('/bookings', { showtime_id: showtimeId, seat_ids: seatIds })).then((r) => syncedBooking(r));
/** The customer went back and chose other seats. */
export const changeSeats = (bookingId, seatIds) => change(() => api.put(`/bookings/${bookingId}/seats`, { seat_ids: seatIds })).then((r) => syncedBooking(r));
/** Food pre-order: map = { food_item_id: quantity } (an empty map removes it). */
export const saveFood = (bookingId, map) => change(() => api.put(`/bookings/${bookingId}/food`, { items: map }));
export const applyPromoCode = (bookingId, code) => change(() => api.post(`/bookings/${bookingId}/promo`, { code }));
export const removePromoCode = (bookingId) => change(() => api.del(`/bookings/${bookingId}/promo`));
/** Step 3: payment. Resolves { ok, message, booking }; ok=false means the (simulated) payment was declined. */
export const payBooking = (bookingId, method, outcome) => change(() => api.post(`/bookings/${bookingId}/pay`, { method, outcome })).then((r) => { if (r?.ok && r?.food_orders?.length) loadFood(); return r; });
/** Cancel a booking (an unpaid hold is simply released). Resolves { refund, booking }. */
export const cancelBookingApi = (bookingId, reason) => change(() => api.post(`/bookings/${bookingId}/cancel`, { reason })).then((r) => { if (r?.food_orders?.length) loadFood(); return r; });

/* --------------------------------------------------------------- staff */

/** Box office sale: seats + snacks + immediate payment. food = { food_item_id: quantity }. */
export const sellAtCounter = ({ showtimeId, seatIds, phone, method, food }) =>
  change(() => api.post('/counter/sale', { showtime_id: showtimeId, seat_ids: seatIds, guest_phone: phone, method, food })).then((r) => { if (r?.food_orders?.length) loadFood(); return r; });
/** Concession board: move a food order one step (PLACED -> PREPARING -> READY -> COLLECTED). */
export const setFoodOrderStatus = (orderId, status) => change(() => api.put(`/food-orders/${orderId}/status`, { status }));
/** Ticket check-in. Resolves the ticket row (the booking is copied into the local tables). */
export const checkInTicket = (code) => change(() => api.post('/tickets/check-in', { code }));

/** The booking row of an answer, read from the local copy (so it has the same shape as everywhere else). */
function syncedBooking(res) {
  return res && res.booking ? q.booking(res.booking.booking_id) : null;
}
