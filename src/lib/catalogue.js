/* Module 2 - movie catalogue: loads genres, movies and reviews from the Laravel API
   (GET /api/catalogue) into the local copy that the public pages read. */
import { api } from './api';
import { syncCatalogue } from './db';

/** Returns true when the catalogue was refreshed; stays silent when the server is offline. */
export async function loadCatalogue() {
  try {
    syncCatalogue(await api.get('/catalogue'));
    return true;
  } catch {
    return false; // offline: the last copy (or the demo data) keeps working
  }
}
