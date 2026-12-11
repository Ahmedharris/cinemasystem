/* Loads the public reference data from the Laravel API into the local copy that the pages read:
   module 2 (genres, movies, reviews) and module 3 (cinemas, screens, seats). */
import { api } from './api';
import { syncCatalogue, syncVenues } from './db';

/** Returns true when the catalogue was refreshed; stays silent when the server is offline. */
export async function loadCatalogue() {
  try {
    syncCatalogue(await api.get('/catalogue'));
    return true;
  } catch {
    return false; // offline: the last copy (or the demo data) keeps working
  }
}

/** Cinemas, screens, seat categories and seats. */
export async function loadVenues() {
  try {
    syncVenues(await api.get('/venues'));
    return true;
  } catch {
    return false;
  }
}

export const loadReferenceData = () => Promise.all([loadCatalogue(), loadVenues()]).then((r) => r.every(Boolean));
