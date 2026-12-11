/* Loads the data from the Laravel API into the local copy that the pages read:
   module 2 (genres, movies, reviews), module 3 (cinemas, screens, seats), module 4 (showtimes, prices),
   module 5 (promotions), module 6 (the signed-in user's bookings) and module 8 (the food menu). */
import { api } from './api';
import { getToken } from './token';
import { auth, syncCatalogue, syncVenues, syncShowtimes, syncPromotions, syncFood } from './db';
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

/** Is the signed-in user an administrator or manager (they see more than the public)? */
function isAdminOrManager() {
  const me = getToken() ? auth.current() : null;
  return !!me && (me.role === 'ADMIN' || me.role === 'MANAGER');
}

export const loadCatalogue = () => pull('/catalogue', syncCatalogue);   // movies, genres, reviews
export const loadVenues = () => pull('/venues', syncVenues);            // cinemas, screens, seats
export const loadShowtimes = () => pull('/showtimes', syncShowtimes);   // shows and their prices

/** Promo codes: staff see every code, everybody else only the codes that can be used now. */
export const loadPromotions = () => pull(isAdminOrManager() ? '/promotions/all' : '/promotions', syncPromotions);

/** Food menu: administrators and managers also get the units sold of every item. */
export const loadFood = () => pull(isAdminOrManager() ? '/food/all' : '/food', syncFood);

/** Everything, in dependency order (shows need movies and screens, bookings need shows and food). */
export async function loadReferenceData() {
  const results = [await loadCatalogue(), await loadVenues(), await loadShowtimes(), await loadPromotions(), await loadFood(), await loadBookings()];
  return results.every(Boolean);
}

/** After signing in: the things that depend on who the user is. */
export function loadAccountData() {
  return Promise.all([loadPromotions(), loadFood(), loadBookings()]);
}
