import { useEffect, useState } from 'react';
import { Wallet, Undo2, TrendingUp, AlertTriangle, WifiOff } from 'lucide-react';
import { useDocumentTitle } from '../../hooks/useDb';
import { api } from '../../lib/api';
import DataTable from '../../components/ui/DataTable';
import { PageHeader, StatCard, StatusBadge, Badge } from '../../components/ui/Misc';
import { money, dateTimeShort, titleCase } from '../../lib/format';

const PERIODS = [{ v: 7, l: 'Last 7 days' }, { v: 30, l: 'Last 30 days' }, { v: 90, l: 'Last 90 days' }, { v: 365, l: 'Last year' }];
const EMPTY = { summary: { gross: 0, refunds: 0, net: 0, count: 0, failed: 0 }, by_method: [], payments: [] };

/** Module 7: the ledger is read from the database (GET /api/payments); the totals are summed there too. */
export default function AdminPayments() {
  useDocumentTitle('Payments · Admin');
  const [days, setDays] = useState(30);
  const [data, setData] = useState(EMPTY);
  const [offline, setOffline] = useState(false);

  useEffect(() => {
    let alive = true;
    api.get(`/payments?days=${days}`)
      .then((res) => { if (alive) { setData(res); setOffline(false); } })
      .catch(() => { if (alive) setOffline(true); });
    return () => { alive = false; };
  }, [days]);

  const t = data.summary;
  const rows = data.payments;
  const cust = (p) => p.customer_name || `Guest ${p.guest_phone || ''}`.trim();

  const columns = [
    { key: 'id', header: '#', sort: (p) => p.payment_id, cell: (p) => <span className="text-fg3">{p.payment_id}</span> },
    { key: 'time', header: 'Date', sort: (p) => p.created_at, cell: (p) => <span className="text-xs text-fg2">{dateTimeShort(p.created_at)}</span> },
    { key: 'ref', header: 'Booking', sort: (p) => p.booking_reference, cell: (p) => <span className="font-semibold tracking-wider">{p.booking_reference}</span> },
    { key: 'cust', header: 'Customer', sort: cust, cell: cust },
    { key: 'type', header: 'Type', sort: (p) => p.payment_type, cell: (p) => <Badge tone={p.payment_type === 'REFUND' ? 'info' : 'ok'}>{titleCase(p.payment_type)}</Badge> },
    { key: 'method', header: 'Method', sort: (p) => p.payment_method, cell: (p) => titleCase(p.payment_method) },
    { key: 'amount', header: 'Amount', sort: (p) => p.amount, cell: (p) => <span className={`font-semibold ${p.payment_type === 'REFUND' ? 'text-info' : ''}`}>{p.payment_type === 'REFUND' ? '− ' : ''}{money(p.amount)}</span>, csv: (p) => (p.payment_type === 'REFUND' ? -p.amount : p.amount) },
    { key: 'status', header: 'Status', sort: (p) => p.payment_status, cell: (p) => <StatusBadge status={p.payment_status} /> },
    { key: 'txn', header: 'Transaction', sort: (p) => p.transaction_reference || '', cell: (p) => <span className="font-mono text-xs text-fg2">{p.transaction_reference || '—'}</span> },
    { key: 'by', header: 'Processed by', sort: (p) => p.processed_by_name || '', cell: (p) => p.processed_by_name || <span className="text-fg3">Online</span>, csv: (p) => p.processed_by_name || 'Online' }
  ];
  return (
    <div>
      <PageHeader title="Payments" subtitle="Every payment attempt and refund. Failed attempts are kept for auditing. Refunds are created automatically when a booking or show is cancelled."
        actions={<select className="select input-sm w-auto" value={days} onChange={(e) => setDays(Number(e.target.value))} aria-label="Period">{PERIODS.map((p) => <option key={p.v} value={p.v}>{p.l}</option>)}</select>} />
      {offline && <div className="mb-4 flex items-center gap-2 rounded-lg border border-bad/40 bg-bad/10 px-4 py-3 text-sm text-bad"><WifiOff size={16} /> Cannot reach the server, so the payments cannot be loaded. Start the backend (<code>php artisan serve</code>) and reload.</div>}
      <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4 mb-6">
        <StatCard icon={Wallet} label="Collected" value={money(t.gross)} hint={`${t.count} successful payments`} />
        <StatCard icon={Undo2} label="Refunded" value={money(t.refunds)} tone="info" />
        <StatCard icon={TrendingUp} label="Net revenue" value={money(t.net)} tone="ok" />
        <StatCard icon={AlertTriangle} label="Failed attempts" value={t.failed} tone="bad" hint="Declined or abandoned" />
      </div>
      {data.by_method.length > 0 && (
        <div className="flex flex-wrap gap-2 mb-4 text-sm">
          {data.by_method.map((m) => <span key={m.payment_method} className="chip">{titleCase(m.payment_method)} <b className="text-gold">{money(m.amount)}</b> <span className="text-fg3">· {m.payments}</span></span>)}
        </div>
      )}
      <DataTable columns={columns} rows={rows} rowKey={(p) => p.payment_id} pageSize={12} exportName="payments" searchText={(p) => `${p.booking_reference} ${cust(p)} ${p.transaction_reference || ''}`} searchPlaceholder="Search booking, customer, transaction…"
        filters={[
          { key: 'type', label: 'All types', options: [{ value: 'PAYMENT', label: 'Payments' }, { value: 'REFUND', label: 'Refunds' }], test: (p, v) => p.payment_type === v },
          { key: 'method', label: 'All methods', options: ['CARD', 'EASYPAISA', 'JAZZCASH', 'CASH'].map((m) => ({ value: m, label: titleCase(m) })), test: (p, v) => p.payment_method === v },
          { key: 'status', label: 'All statuses', options: ['SUCCESS', 'FAILED'].map((m) => ({ value: m, label: titleCase(m) })), test: (p, v) => p.payment_status === v }
        ]} />
    </div>
  );
}
