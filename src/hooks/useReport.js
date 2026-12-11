import { useEffect, useState } from 'react';
import { api } from '../lib/api';

/**
 * Module 9: loads one report from the server (the figures are aggregate SQL queries in ReportController).
 * Returns { data, offline, loading }. `data` stays null until the first answer. `refreshMs` re-reads it on a timer.
 */
export function useReport(path, refreshMs = 0) {
  const [state, setState] = useState({ data: null, offline: false, loading: true });

  useEffect(() => {
    let alive = true;
    const load = () => api.get(path)
      .then((data) => { if (alive) setState({ data, offline: false, loading: false }); })
      .catch(() => { if (alive) setState((s) => ({ ...s, offline: true, loading: false })); });
    setState((s) => ({ ...s, loading: true }));
    load();
    const timer = refreshMs ? setInterval(load, refreshMs) : null;
    return () => { alive = false; if (timer) clearInterval(timer); };
  }, [path, refreshMs]);

  return state;
}

/** "2026-12-12" -> "Sat 12" for the chart axis. */
export function dayLabel(date) {
  return new Date(`${date}T00:00:00`).toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric' });
}

/** Chart bars from a revenue_by_day list. */
export const dayBars = (list) => list.map((d) => ({ ...d, label: dayLabel(d.date) }));
