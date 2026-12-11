import { useEffect } from 'react';
import { loadTakenSeats } from '../lib/bookings';

/** Keeps the seat list of a show fresh while a seat map is on screen (other customers book at the same time). */
export function useTakenSeats(showId, everyMs = 15000) {
  useEffect(() => {
    if (!showId) return undefined;
    loadTakenSeats(showId);
    const id = setInterval(() => { if (document.visibilityState === 'visible') loadTakenSeats(showId); }, everyMs);
    return () => clearInterval(id);
  }, [showId, everyMs]);
}
