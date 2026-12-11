import { Link } from 'react-router-dom';
import { Wallet, Ticket, CalendarCheck, Gauge, ScanLine, CalendarPlus, ArrowRight, WifiOff } from 'lucide-react';
import { useDb, useDocumentTitle } from '../../hooks/useDb';
import { useReport, dayBars } from '../../hooks/useReport';
import { useAuth } from '../../context/AuthContext';
import { q, now, parseDT } from '../../lib/db';
import { StatCard, PageHeader, ProgressBar, StatusBadge, Badge } from '../../components/ui/Misc';
import { BarChart, HBars, Donut } from '../../components/ui/Charts';
import { money, time24, timeAgo, titleCase } from '../../lib/format';

const EMPTY = {
  revenue_by_day: [], upcoming_bookings: 0, avg_occupancy_48h: 0, payment_split: [], top_movies: [],
  revenue_by_cinema: null, food_sales: null, recent_bookings: [], todays_shows: []
};

/** Module 9: every number on this page comes from GET /api/reports/dashboard (aggregate SQL in the database). */
export default function AdminDashboard() {
  useDb();
  useDocumentTitle('Dashboard');
  const { user, cinemaScope: scope, isAdmin } = useAuth();
  const { data, offline } = useReport('/reports/dashboard', 30000);
  const d = data || EMPTY;

  const bars = dayBars(d.revenue_by_day);
  const today = d.revenue_by_day[d.revenue_by_day.length - 1] || { value: 0, tickets: 0 };
  const week = d.revenue_by_day.reduce((a, r) => a + r.value, 0);
  const split = d.payment_split.map((s) => ({ ...s, label: titleCase(s.label) }));
  const cinemaName = scope && q.cinema(scope) ? q.cinema(scope).cinema_name : null;

  return (
    <div className="space-y-6">
      <PageHeader title={`Welcome back, ${user.role === 'ADMIN' ? user.full_name : user.full_name.split(' ')[0]}`} subtitle={`Here is what is happening ${cinemaName ? `at ${cinemaName}` : 'across all cinemas'} today.`}
        actions={<><Link to="/admin/counter" className="btn btn-primary"><Ticket size={16} /> New counter sale</Link><Link to="/admin/checkin" className="btn btn-secondary"><ScanLine size={16} /> Check-in</Link>{user.role !== 'BOX_OFFICE' && <Link to="/admin/showtimes" className="btn btn-outline"><CalendarPlus size={16} /> Schedule show</Link>}</>} />

      {offline && <div className="flex items-center gap-2 rounded-lg border border-bad/40 bg-bad/10 px-4 py-3 text-sm text-bad"><WifiOff size={16} /> Cannot reach the server, so the figures cannot be loaded. Start the backend (<code>php artisan serve</code>) and reload.</div>}

      <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <StatCard icon={Wallet} label="Revenue today" value={money(today.value)} hint={`${money(week)} in the last 7 days`} />
        <StatCard icon={Ticket} label="Tickets sold today" value={today.tickets} hint="Web and counter sales" tone="info" />
        <StatCard icon={CalendarCheck} label="Upcoming bookings" value={d.upcoming_bookings} hint="Confirmed, show not yet started" tone="ok" />
        <StatCard icon={Gauge} label="Avg occupancy (48h)" value={`${d.avg_occupancy_48h}%`} hint="Upcoming shows on sale" tone="warn" />
      </div>

      <div className="grid gap-6 xl:grid-cols-3">
        <div className="card card-pad xl:col-span-2">
          <div className="flex items-center justify-between mb-5"><h3 className="font-semibold">Net revenue — last 7 days</h3><Link to="/admin/reports" className="text-xs text-gold font-semibold">Full report <ArrowRight size={12} className="inline" /></Link></div>
          {bars.length ? <BarChart data={bars} format={(v) => (v >= 1000 ? `${Math.round(v / 100) / 10}k` : v)} /> : <p className="text-sm text-fg3 py-10 text-center">{offline ? 'Not available offline.' : 'Loading…'}</p>}
        </div>
        <div className="card card-pad">
          <h3 className="font-semibold mb-5">Payment methods <span className="text-fg3 font-normal text-xs">· 30 days</span></h3>
          <Donut data={split} centerLabel="Methods" centerValue={split.length} size={150} thickness={20} />
        </div>
      </div>

      <div className="grid gap-6 xl:grid-cols-3">
        <div className="card card-pad">
          <h3 className="font-semibold mb-5">Top movies <span className="text-fg3 font-normal text-xs">· tickets, 30 days</span></h3>
          <HBars data={d.top_movies} format={(v) => `${v} tickets`} />
        </div>
        <div className="card card-pad">
          {isAdmin ? (
            <>
              <h3 className="font-semibold mb-5">Revenue by cinema <span className="text-fg3 font-normal text-xs">· 30 days</span></h3>
              <HBars data={d.revenue_by_cinema || []} format={money} color="var(--color-info)" />
            </>
          ) : (
            <>
              <h3 className="font-semibold mb-5">Best-selling food <span className="text-fg3 font-normal text-xs">· 30 days</span></h3>
              <HBars data={d.food_sales || []} format={(v) => `${v} sold`} color="var(--color-info)" />
            </>
          )}
        </div>
        <div className="card card-pad">
          <div className="flex items-center justify-between mb-4"><h3 className="font-semibold">Recent bookings</h3><Link to="/admin/bookings" className="text-xs text-gold font-semibold">View all</Link></div>
          <ul className="divide-y divide-line">
            {d.recent_bookings.map((b) => (
              <li key={b.booking_id} className="py-2.5 flex items-center justify-between gap-3 text-sm">
                <div className="min-w-0"><div className="font-semibold tracking-wide">{b.booking_reference}</div><div className="text-xs text-fg3 truncate">{b.movie_title} · {timeAgo(b.booking_time)}</div></div>
                <div className="text-right shrink-0"><div className="font-semibold text-xs">{money(b.total_amount)}</div><StatusBadge status={b.booking_status} /></div>
              </li>
            ))}
            {!d.recent_bookings.length && <li className="py-6 text-center text-sm text-fg3">No bookings yet.</li>}
          </ul>
        </div>
      </div>

      <div className="card overflow-hidden">
        <div className="p-5 flex items-center justify-between border-b border-line"><h3 className="font-semibold">Today's shows</h3><Link to="/admin/showtimes" className="text-xs text-gold font-semibold">Manage showtimes</Link></div>
        <div className="tbl-wrap">
          <table className="tbl">
            <thead><tr><th>Time</th><th>Movie</th><th>Cinema · Screen</th><th>Occupancy</th><th>Seats</th><th>Status</th></tr></thead>
            <tbody>
              {d.todays_shows.map((s) => {
                const over = parseDT(s.end_time) < now();
                return (
                  <tr key={s.showtime_id}>
                    <td className="font-display font-bold">{time24(s.start_time)}</td>
                    <td className="font-medium">{s.movie_title}</td>
                    <td className="text-fg2">{s.cinema_name} · {s.screen_name}</td>
                    <td className="min-w-[10rem]"><div className="flex items-center gap-3"><div className="flex-1"><ProgressBar pct={s.pct} tone="auto" /></div><span className="text-xs text-fg2 w-9">{s.pct}%</span></div></td>
                    <td className="text-fg2">{s.taken}/{s.capacity}</td>
                    <td>{over && s.show_status === 'ON_SALE' ? <Badge tone="muted">Finished</Badge> : <StatusBadge status={s.show_status} label={titleCase(s.show_status)} />}</td>
                  </tr>
                );
              })}
              {!d.todays_shows.length && <tr><td colSpan={6} className="text-center text-fg3 py-8">No shows scheduled today.</td></tr>}
            </tbody>
          </table>
        </div>
      </div>
    </div>
  );
}
