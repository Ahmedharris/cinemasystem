/* Loads the data from the Laravel API into the local copy that the pages read:
   module 2 (genres, movies, reviews), module 3 (cinemas, screens, seats), module 4 (showtimes, prices),
   module 5 (promotions) and module 6 (the signed-in user's bookings). */
import { api } from './api';
import { getToken } from './token';
import { auth, syncCatalogue, syncVenues, syncShowtimes, syncPromotions } from './db';
import { loadBookings } from './bookings';

/** Returns true when the data was refreshed; stays silent when the server is offline. */
async function pull(path, sync) {
  try {
    sync(await api.get(path));
    return true;
  } catch {
    return false; // offline: the last copy (or the demo data) keeps working
  }
}

export const loadCatalogue = () => pull('/catalogue', syncCatalogue);   // movies, genres, reviews
export const loadVenues = () => pull('/venues', syncVenues);            // cinemas, screens, seats
export const loadShowtimes = () => pull('/showtimes', syncShowtimes);   // shows and their prices

/** Promo codes: staff see every code, everybody else only the codes that can be used now. */
export function loadPromotions() {
  const me = getToken() ? auth.current() : null;
  const staff = !!me && (me.role === 'ADMIN' || me.role === 'MANAGER');
  return pull(staff ? '/promotions/all' : '/promotions', syncPromotions);
}

/** Everything, in dependency order (shows need movies and screens, bookings need shows). */
export async function loadReferenceData() {
  const results = [await loadCatalogue(), await loadVenues(), await loadShowtimes(), await loadPromotions(), await loadBookings()];
  return results.every(Boolean);
}

/** After signing in: the things that depend on who the user is. */
export function loadAccountData() {
  return Promise.all([loadPromotions(), loadBookings()]);
}
