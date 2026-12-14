import { useEffect, useState } from 'react';
import { Plus, Pencil, Trash2, ChevronRight, WifiOff } from 'lucide-react';
import { useDb, useDocumentTitle } from '../../hooks/useDb';
import { useAuth } from '../../context/AuthContext';
import { useUI } from '../../context/UIContext';
import { q, table, parseDT, now, fmtD } from '../../lib/db';
import { api } from '../../lib/api';
import { loadFood } from '../../lib/catalogue';
import { loadBookings, setFoodOrderStatus } from '../../lib/bookings';
import DataTable from '../../components/ui/DataTable';
import { FormModal } from '../../components/ui/Form';
import { PageHeader, StatusBadge, Tabs } from '../../components/ui/Misc';
import { money, titleCase, time24, dateShort } from '../../lib/format';

const NEXT = { PLACED: 'PREPARING', PREPARING: 'READY', READY: 'COLLECTED' };
const COLS = [{ s: 'PLACED', label: 'New', tone: 'text-warn' }, { s: 'PREPARING', label: 'Preparing', tone: 'text-info' }, { s: 'READY', label: 'Ready for pickup', tone: 'text-ok' }, { s: 'COLLECTED', label: 'Collected today', tone: 'text-fg3' }];
const offlineBanner = (text) => <div className="mb-4 flex items-center gap-2 rounded-lg border border-bad/40 bg-bad/10 px-4 py-3 text-sm text-bad"><WifiOff size={16} /> {text} Start the backend (<code>php artisan serve</code>) and reload.</div>;

/** Order board: the orders come from the server with the bookings of the cinema; moving an order is checked there. */
function Orders() {
  const { cinemaScope: scope } = useAuth();
  const { toast } = useUI();
  const [offline, setOffline] = useState(false);
  const [busy, setBusy] = useState(null);
  useEffect(() => {
    const refresh = () => loadBookings().then((ok) => setOffline(!ok));
    refresh();
    const id = setInterval(() => { if (document.visibilityState === 'visible') refresh(); }, 15000); // new pre-orders appear on their own
    return () => clearInterval(id);
  }, []);
  const today = fmtD(now());
  const orders = table('food_order').filter((o) => {
    const b = q.booking(o.booking_id);
    if (!b || (b.booking_status !== 'CONFIRMED' && o.order_status !== 'CANCELLED')) return false;
    const s = q.showtime(b.showtime_id);
    if (scope && q.screen(s.screen_id).cinema_id !== scope) return false;
    if (o.order_status === 'CANCELLED') return false;
    if (o.order_status === 'COLLECTED') return s.start_time.startsWith(today);
    return parseDT(s.end_time) >= now();
  });
  const advance = async (o) => {
    setBusy(o.food_order_id);
    try {
      await setFoodOrderStatus(o.food_order_id, NEXT[o.order_status]);
      toast.success(`Order F${String(o.food_order_id).padStart(5, '0')} → ${titleCase(NEXT[o.order_status])}`);
    } catch (e) { toast.fail(e); loadBookings(); } finally { setBusy(null); }
  };
  return (
    <>
      {offline && offlineBanner('Cannot reach the server, so the orders cannot be updated.')}
      <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-4 items-start">
        {COLS.map((col) => {
          const list = orders.filter((o) => o.order_status === col.s).sort((a, b) => q.showtime(q.booking(a.booking_id).showtime_id).start_time.localeCompare(q.showtime(q.booking(b.booking_id).showtime_id).start_time));
          return (
            <div key={col.s} className="rounded-2xl bg-panel border border-line p-3">
              <div className="flex items-center justify-between px-2 py-2 mb-2"><h3 className={`font-semibold text-sm ${col.tone}`}>{col.label}</h3><span className="badge badge-muted">{list.length}</span></div>
              <div className="space-y-3">
                {list.map((o) => {
                  const b = q.booking(o.booking_id); const s = q.showtime(b.showtime_id);
                  const lines = table('order_detail').filter((d) => d.food_order_id === o.food_order_id);
                  return (
                    <div key={o.food_order_id} className="card p-3.5">
                      <div className="flex justify-between items-start gap-2"><span className="font-display font-bold tracking-wider">F{String(o.food_order_id).padStart(5, '0')}</span><span className="text-xs text-fg2">{dateShort(s.start_time)} {time24(s.start_time)}</span></div>
                      <div className="text-xs text-fg3 truncate mb-2">{q.movie(s.movie_id).title} · {b.booking_reference}</div>
                      <ul className="text-sm space-y-0.5">{lines.map((d) => <li key={d.order_detail_id}>{d.quantity}× {q.foodItem(d.food_item_id)?.item_name || 'Item'}</li>)}</ul>
                      <div className="flex items-center justify-between mt-3 pt-3 border-t border-line"><span className="text-sm font-semibold text-gold">{money(o.total_amount)}</span>
                        {NEXT[o.order_status] && <button className="btn btn-secondary btn-sm" disabled={busy === o.food_order_id} onClick={() => advance(o)}>{titleCase(NEXT[o.order_status])} <ChevronRight size={14} /></button>}</div>
                    </div>
                  );
                })}
                {!list.length && <p className="text-xs text-fg3 text-center py-6">Nothing here</p>}
              </div>
            </div>
          );
        })}
      </div>
    </>
  );
}

export default function AdminFood() {
  useDb();
  useDocumentTitle('Food · Admin');
  const { toast, confirm } = useUI();
  const [tab, setTab] = useState('orders');
  const [edit, setEdit] = useState(null);
  const [offline, setOffline] = useState(false);
  useEffect(() => { loadFood().then((ok) => setOffline(!ok)); }, []);
  const fields = [
    { name: 'item_name', label: 'Item name', required: true, full: true },
    { name: 'category', label: 'Category', type: 'select', required: true, options: ['SNACKS', 'MEALS', 'DRINKS', 'DESSERTS', 'COMBOS'].map((c) => ({ value: c, label: titleCase(c) })) },
    { name: 'current_price', label: 'Price (Rs.)', type: 'number', required: true, min: 1 },
    { name: 'stock_quantity', label: 'Stock quantity', type: 'number', required: true, min: 0, max: 999999 },
    { name: 'description', label: 'Description', type: 'textarea', rows: 2 },
    { name: 'emoji', label: 'Emoji', placeholder: '🍿', hint: 'Shown on the website menu.' },
    { name: 'availability_status', label: 'Availability', type: 'select', noBlank: true, options: [{ value: 'AVAILABLE', label: 'Available' }, { value: 'UNAVAILABLE', label: 'Sold out' }] }
  ];
  // Every change goes to the database through the API (names, prices and sold-out items are checked there), then the menu is reloaded.
  const body = (f, patch = {}) => ({
    item_name: f.item_name, category: f.category, description: f.description || null, emoji: f.emoji || null,
    current_price: Number(f.current_price),
    stock_quantity: Number(f.stock_quantity ?? (f.availability_status === 'AVAILABLE' ? 100 : 0)),
    availability_status: f.availability_status, ...patch
  });
  const save = async (v) => {
    if (edit.food_item_id) { await api.put(`/food/${edit.food_item_id}`, body(v)); toast.success('Item updated.'); } else { await api.post('/food', body(v)); toast.success('Item added.'); }
    await loadFood();
  };
  const toggle = async (f) => {
    const nextStatus = f.availability_status === 'AVAILABLE' ? 'UNAVAILABLE' : 'AVAILABLE';
    const nextStock = nextStatus === 'AVAILABLE' && Number(f.stock_quantity || 0) <= 0 ? 100 : (f.stock_quantity ?? 100);
    try { await api.put(`/food/${f.food_item_id}`, body(f, { availability_status: nextStatus, stock_quantity: nextStock })); await loadFood(); } catch (e) { toast.fail(e); }
  };
  const del = async (f) => {
    if (!(await confirm({ title: `Delete ${f.item_name}?`, message: 'Items that were ordered before cannot be deleted — mark them as sold out instead.', confirmText: 'Delete', danger: true }))) return;
    try { await api.del(`/food/${f.food_item_id}`); await loadFood(); toast.success('Item deleted.'); } catch (e) { toast.fail(e); }
  };
  const columns = [
    { key: 'item', header: 'Item', sort: (f) => f.item_name, cell: (f) => <div className="flex items-center gap-3"><span className="text-2xl">{f.emoji}</span><div><div className="font-semibold">{f.item_name}</div><div className="text-xs text-fg3 line-clamp-1 max-w-xs">{f.description}</div></div></div> },
    { key: 'cat', header: 'Category', sort: (f) => f.category, cell: (f) => titleCase(f.category) },
    { key: 'price', header: 'Price', sort: (f) => f.current_price, cell: (f) => <span className="font-semibold">{money(f.current_price)}</span> },
    { key: 'stock', header: 'Stock', sort: (f) => f.stock_quantity ?? 100, cell: (f) => f.stock_quantity ?? 100 },
    { key: 'sold', header: 'Units sold', sort: (f) => f.units_sold || 0, cell: (f) => f.units_sold || 0 },
    { key: 'st', header: 'Availability', sort: (f) => f.availability_status, cell: (f) => <button onClick={() => toggle(f)} title="Click to toggle"><StatusBadge status={f.availability_status} label={f.availability_status === 'AVAILABLE' ? 'Available' : 'Sold out'} /></button> },
    { key: 'act', header: '', className: 'text-right', cell: (f) => <div className="flex justify-end gap-1"><button className="btn btn-ghost btn-icon" onClick={() => setEdit(f)}><Pencil size={16} /></button><button className="btn btn-ghost btn-icon text-bad" onClick={() => del(f)}><Trash2 size={16} /></button></div> }
  ];
  return (
    <div>
      <PageHeader title="Food & orders" subtitle="Run the concession counter: fulfil pre-orders and manage the menu."
        actions={tab === 'menu' ? <button className="btn btn-primary" onClick={() => setEdit({ category: 'SNACKS', stock_quantity: 100, availability_status: 'AVAILABLE' })}><Plus size={16} /> Add item</button> : null} />
      <Tabs className="mb-5" value={tab} onChange={setTab} tabs={[{ value: 'orders', label: 'Order board' }, { value: 'menu', label: 'Menu', count: q.food().length }]} />
      {tab === 'orders' ? <Orders /> : (
        <>
          {offline && offlineBanner('Cannot reach the server, so you are seeing a saved copy and changes cannot be stored.')}
          <DataTable columns={columns} rows={q.food()} rowKey={(f) => f.food_item_id} searchText={(f) => `${f.item_name} ${f.category}`} exportName="menu" filters={[{ key: 'cat', label: 'All categories', options: ['SNACKS', 'MEALS', 'DRINKS', 'DESSERTS', 'COMBOS'].map((c) => ({ value: c, label: titleCase(c) })), test: (f, v) => f.category === v }]} emptyTitle="No menu items" />
        </>
      )}
      <FormModal open={!!edit} title={edit && edit.food_item_id ? 'Edit item' : 'Add menu item'} fields={fields} initial={edit || {}} onSubmit={save} onClose={() => setEdit(null)} />
    </div>
  );
}
