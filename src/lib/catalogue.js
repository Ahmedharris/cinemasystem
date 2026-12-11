/* Loads the reference data from the Laravel API into the local copy that the pages read:
   module 2 (genres, movies, reviews), module 3 (cinemas, screens, seats) and module 4 (showtimes, prices). */
import { api } from './api';
import { syncCatalogue, syncVenues, syncShowtimes } from './db';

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

/** Everything, in dependency order (shows need movies and screens). */
export async function loadReferenceData() {
  const a = await loadCatalogue();
  const b = await loadVenues();
  const c = await loadShowtimes();
  return a && b && c;
}
