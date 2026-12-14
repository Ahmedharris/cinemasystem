import { useState } from 'react';
import { Link } from 'react-router-dom';
import { Ticket } from 'lucide-react';
import { useDb, useDocumentTitle } from '../hooks/useDb';
import { q } from '../lib/db';
import { PageHeader, EmptyState } from '../components/ui/Misc';
import MenuIcon from '../components/MenuIcon';
import { money, titleCase } from '../lib/format';

const CATS = ['ALL', 'COMBOS', 'SNACKS', 'MEALS', 'DRINKS', 'DESSERTS'];

export default function FoodMenu() {
  useDb();
  useDocumentTitle('Food & drinks');
  const [cat, setCat] = useState('ALL');
  const items = q.food().filter((f) => cat === 'ALL' || f.category === cat);
  return (
    <div className="container-x py-10">
      <PageHeader title="Food & drinks" subtitle="Order with your tickets and collect at the counter for the same price." actions={<Link to="/movies" className="btn btn-primary"><Ticket size={16} /> Book & pre-order</Link>} />
      <div className="flex gap-2 overflow-x-auto no-scrollbar pb-3 mb-4">
        {CATS.map((c) => <button key={c} className={`chip ${cat === c ? 'chip-active' : ''}`} onClick={() => setCat(c)}>{c === 'ALL' ? 'Everything' : titleCase(c)}</button>)}
      </div>
      {!items.length && <EmptyState title="No items available" text="Check back later or choose another category." />}
      <div className="grid gap-x-10 sm:grid-cols-2">
        {items.map((f) => {
          const off = f.availability_status !== 'AVAILABLE' || (f.stock_quantity != null && f.stock_quantity <= 0);
          return (
            <div key={f.food_item_id} className={`border-t border-line py-6 flex gap-4 ${off ? 'opacity-65' : ''}`}>
              <MenuIcon category={f.category} />
              <div className="min-w-0 flex-1">
                <div className="flex items-start justify-between gap-3">
                  <h3 className="font-semibold">{f.item_name}</h3>
                  {off ? <span className="badge badge-bad">Sold out</span> : <span className="text-sm font-semibold whitespace-nowrap">{money(f.current_price)}</span>}
                </div>
                <p className="text-sm text-fg2 mt-1">{f.description}</p>
              </div>
            </div>
          );
        })}
      </div>
    </div>
  );
}
