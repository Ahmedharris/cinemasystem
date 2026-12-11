import { useState } from 'react';
import { Wallet, Undo2, Ticket, Popcorn, Printer, Download, WifiOff } from 'lucide-react';
import { useDb, useDocumentTitle } from '../../hooks/useDb';
import { useReport, dayBars } from '../../hooks/useReport';
import { useAuth } from '../../context/AuthContext';
import { q } from '../../lib/db';
import { PageHeader, StatCard, Tabs } from '../../components/ui/Misc';
import { BarChart, HBars, Donut } from '../../components/ui/Charts';
import { money, downloadCSV, titleCase } from '../../lib/format';

const EMPTY = {
  payments: { gross: 0, refunds: 0, net: 0, failed: 0, count: 0 }, tickets_sold: 0, food_sales: [], food_revenue: 0, tickets_by_movie: [],
  payment_split: [], top_customers: { average: 0, customers: [] }, revenue_by_day: [], occupancy_by_slot: [], revenue_by_cinema: null, promotions: []
};

/** Module 9: the whole report is one request (GET /api/reports/summary?days=N); the database does all the adding up. */
export default function AdminReports() {
  useDb();
  useDocumentTitle('Reports · Admin');
  const { cinemaScope: scope, isAdmin } = useAuth();
  const [days, setDays] = useState(30);
  const { data, offline, loading } = useReport(`/reports/summary?days=${days}`);
  const r = data || EMPTY;

  const pay = r.payments;
  const chartDays = dayBars(r.revenue_by_day);
  const split = r.payment_split.map((s) => ({ ...s, label: titleCase(s.label) }));
  const cust = r.top_customers;
  const unitsSold = r.food_sales.reduce((a, f) => a + f.value, 0);
  const cinemaName = scope && q.cinema(scope) ? q.cinema(scope).cinema_name : null;

  const exportAll = () => downloadCSV(`qissa-report-${days || 'all'}d`, [
    ['Metric', 'Value'], ['Gross collected', pay.gross], ['Refunds', pay.refunds], ['Net revenue', pay.net], ['Tickets sold', r.tickets_sold], ['Food revenue', r.food_revenue], [],
    ['Movie', 'Tickets'], ...r.tickets_by_movie.map((m) => [m.label, m.value]), [],
    ['Customer', 'Bookings', 'Spent'], ...cust.customers.map((c) => [c.label, c.bookings, c.value])
  ]);

  return (
    <div>
      <PageHeader title="Reports" subtitle={`Sales and operations summary ${cinemaName ? `for ${cinemaName}` : 'for all cinemas'}.`}
        actions={<><button className="btn btn-secondary" onClick={exportAll} disabled={!data}><Download size={16} /> Export CSV</button><button className="btn btn-outline" onClick={() => window.print()}><Printer size={16} /> Print</button></>} />
      <Tabs className="mb-6 no-print" value={days} onChange={setDays} tabs={[{ value: 7, label: 'Last 7 days' }, { value: 30, label: 'Last 30 days' }, { value: 90, label: 'Last 90 days' }, { value: 0, label: 'All time' }]} />
      {offline && <div className="mb-6 flex items-center gap-2 rounded-lg border border-bad/40 bg-bad/10 px-4 py-3 text-sm text-bad"><WifiOff size={16} /> Cannot reach the server, so the report cannot be loaded. Start the backend (<code>php artisan serve</code>) and reload.</div>}

      <div className={`transition-opacity ${loading && data ? 'opacity-60' : ''}`}>
        <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4 mb-6">
          <StatCard icon={Wallet} label="Net revenue" value={money(pay.net)} hint={`${money(pay.gross)} collected`} />
          <StatCard icon={Undo2} label="Refunds" value={money(pay.refunds)} tone="info" hint={`${pay.failed} failed attempts`} />
          <StatCard icon={Ticket} label="Tickets sold" value={r.tickets_sold} tone="ok" hint={r.tickets_sold ? `${money(pay.gross / Math.max(1, r.tickets_sold))} per ticket` : ''} />
          <StatCard icon={Popcorn} label="Food revenue" value={money(r.food_revenue)} tone="warn" hint={`${unitsSold} items sold`} />
        </div>

        <div className="grid gap-6 xl:grid-cols-3 mb-6">
          <div className="card card-pad xl:col-span-2"><h3 className="font-semibold mb-5">Net revenue by day <span className="text-fg3 font-normal text-xs">· last {chartDays.length} days</span></h3>{chartDays.length ? <BarChart data={chartDays} format={(v) => (v >= 1000 ? `${Math.round(v / 100) / 10}k` : v)} height={230} /> : <p className="text-sm text-fg3 py-10 text-center">{loading ? 'Loading…' : 'No data.'}</p>}</div>
          <div className="card card-pad"><h3 className="font-semibold mb-5">Payment methods</h3>{split.length ? <Donut data={split} size={150} thickness={20} centerLabel="Methods" centerValue={split.length} /> : <p className="text-sm text-fg3 py-8 text-center">No payments in this period.</p>}</div>
        </div>

        <div className="grid gap-6 xl:grid-cols-3 mb-6">
          <div className="card card-pad"><h3 className="font-semibold mb-5">Tickets by movie</h3><HBars data={r.tickets_by_movie.slice(0, 8)} format={(v) => `${v}`} /></div>
          <div className="card card-pad"><h3 className="font-semibold mb-5">Occupancy by start time</h3><HBars data={r.occupancy_by_slot} max={100} format={(v) => `${v}%`} color="var(--color-info)" empty="No shows in this period." /></div>
          {isAdmin ? <div className="card card-pad"><h3 className="font-semibold mb-5">Revenue by cinema</h3><HBars data={r.revenue_by_cinema || []} format={money} color="var(--color-ok)" /></div>
            : <div className="card card-pad"><h3 className="font-semibold mb-5">Best-selling food</h3><HBars data={r.food_sales.slice(0, 6)} format={(v) => `${v} sold`} color="var(--color-ok)" /></div>}
        </div>

        <div className="grid gap-6 xl:grid-cols-2">
          <div className="card overflow-hidden">
            <div className="p-5 border-b border-line"><h3 className="font-semibold">Top customers</h3><p className="text-xs text-fg3 mt-0.5">Customers spending above the average of {money(cust.average)}</p></div>
            <table className="tbl"><thead><tr><th>Customer</th><th>Bookings</th><th>Spent</th></tr></thead><tbody>
              {cust.customers.slice(0, 8).map((c) => <tr key={c.user_id}><td className="font-medium">{c.label}</td><td>{c.bookings}</td><td className="font-semibold">{money(c.value)}</td></tr>)}
              {!cust.customers.length && <tr><td colSpan={3} className="text-center text-fg3 py-6">No data.</td></tr>}
            </tbody></table>
          </div>
          <div className="card overflow-hidden">
            <div className="p-5 border-b border-line"><h3 className="font-semibold">Promotion performance</h3><p className="text-xs text-fg3 mt-0.5">All time, confirmed bookings only</p></div>
            <table className="tbl"><thead><tr><th>Code</th><th>Redemptions</th><th>Discount given</th></tr></thead><tbody>
              {r.promotions.map((p) => <tr key={p.promotion_id}><td className="font-mono font-bold tracking-wider text-gold">{p.promo_code}</td><td>{p.uses}</td><td>{money(p.discount)}</td></tr>)}
              {!r.promotions.length && <tr><td colSpan={3} className="text-center text-fg3 py-6">No promotions yet.</td></tr>}
            </tbody></table>
          </div>
          <div className="card overflow-hidden xl:col-span-2">
            <div className="p-5 border-b border-line"><h3 className="font-semibold">Food sales</h3></div>
            <table className="tbl"><thead><tr><th>Item</th><th>Units</th><th>Revenue</th></tr></thead><tbody>
              {r.food_sales.map((f) => <tr key={f.label}><td className="font-medium">{f.label}</td><td>{f.value}</td><td>{money(f.revenue)}</td></tr>)}
              {!r.food_sales.length && <tr><td colSpan={3} className="text-center text-fg3 py-6">No food sold in this period.</td></tr>}
            </tbody></table>
          </div>
        </div>
      </div>
    </div>
  );
}
