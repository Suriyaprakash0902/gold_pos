import { useQuery } from '@tanstack/react-query';
import { AlertTriangle, ClipboardCheck, ShoppingCart, Zap } from 'lucide-react';
import { Link, useNavigate } from 'react-router-dom';
import { Bar, BarChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';
import { Button, Card, PageHeader, Skeleton, Stat, StatusBadge } from '@/components/ui';
import { get } from '@/lib/api';
import { dateTime, grams, label, money, moneyShort } from '@/lib/format';
import { useCan, useSession } from '@/store/session';

type Dash = {
  today: { invoices: number; sales: string; net_weight_sold: string; exchange_credit: string; gross_profit?: string; expenses?: string; purchases?: string };
  stock: { code: string; name: string; net_weight: string; fine_weight: string; qty: string }[];
  old_metal: { code: string; name: string; net_weight: string; fine_weight: string }[];
  trend: { date: string; total: string; invoices: number }[];
  top_products: { name: string; net_weight: string; total: string }[];
  by_location: { name: string; total: string; invoices: number }[];
  recent: { id: number; invoice_number: string; sale_type: string; status: string; invoice_total: string; finalized_at: string; customer: string | null }[];
  low_stock_count: number; pending_approvals: number; supplier_outstanding?: string; customer_outstanding?: string;
  payments_today?: { method: string; net: string }[];
  rates: { purity_id: number; label: string; metal_code: string; sell: { rate_per_gram: string; is_current: boolean } | null; buy: { rate_per_gram: string } | null }[];
};

export default function Dashboard() {
  const can = useCan();
  const nav = useNavigate();
  const name = useSession((s) => s.me?.user.name);
  const loc = useSession((s) => s.locationId);
  const q = useQuery({ queryKey: ['dashboard', loc], queryFn: () => get<{ data: Dash }>('/dashboard').then((r) => r.data), refetchInterval: 60_000 });
  const d = q.data;
  const st = (code: string) => d?.stock.find((s) => s.code === code);
  const om = (code: string) => d?.old_metal.find((s) => s.code === code);
  return (
    <div className="mx-auto max-w-7xl p-4 lg:p-6">
      <PageHeader title={`Good ${new Date().getHours() < 12 ? 'morning' : new Date().getHours() < 17 ? 'afternoon' : 'evening'}, ${name?.split(' ')[0] ?? ''}`} subtitle="Today at this location"
        actions={<>
          {can('sales.create') && <Button onClick={() => nav('/pos')} icon={<ShoppingCart className="size-4" />}>New bill</Button>}
          {can('sales.quick_sale') && <Button variant="gold" onClick={() => nav('/quick-sale')} icon={<Zap className="size-4" />}>Quick sale</Button>}
        </>} />
      {q.isLoading ? <div className="grid gap-3 md:grid-cols-4">{Array.from({ length: 8 }).map((_, i) => <Skeleton key={i} className="h-20" />)}</div> : d && (
        <div className="space-y-4">
          {d.rates.some((r) => r.sell && !r.sell.is_current) && (
            <Link to="/rates" className="flex items-center gap-2 rounded-lg bg-red-50 px-4 py-2.5 text-sm font-medium text-red-700"><AlertTriangle className="size-4" />Today's metal rates are not updated. Billing is blocked until rates are entered →</Link>
          )}
          {d.pending_approvals > 0 && (
            <Link to="/approvals" className="flex items-center gap-2 rounded-lg bg-amber-50 px-4 py-2.5 text-sm font-medium text-amber-800"><ClipboardCheck className="size-4" />{d.pending_approvals} request(s) waiting for approval →</Link>
          )}
          <div className="grid grid-cols-2 gap-3 md:grid-cols-4">
            <Stat tone="emerald" label="Today's sales" value={moneyShort(d.today.sales)} hint={`${d.today.invoices} invoices · ${grams(d.today.net_weight_sold)}`} />
            {d.today.gross_profit !== undefined && <Stat tone="emerald" label="Gross profit" value={moneyShort(d.today.gross_profit)} hint={`Expenses ${money(d.today.expenses)}`} />}
            {d.today.purchases !== undefined && <Stat label="Today's purchases" value={moneyShort(d.today.purchases)} />}
            <Stat tone="gold" label="Old gold credit today" value={moneyShort(d.today.exchange_credit)} />
            <Stat tone="gold" label="Gold stock" value={grams(st('gold')?.net_weight ?? 0)} hint={`Fine ${grams(st('gold')?.fine_weight ?? 0)}`} />
            <Stat tone="silver" label="Silver stock" value={grams(st('silver')?.net_weight ?? 0, 1)} hint={`Fine ${grams(st('silver')?.fine_weight ?? 0, 1)}`} />
            <Stat label="Old gold / silver" value={`${grams(om('gold')?.net_weight ?? 0)}`} hint={`Silver ${grams(om('silver')?.net_weight ?? 0, 1)}`} />
            {d.customer_outstanding !== undefined && <Stat tone="red" label="Customer dues" value={moneyShort(d.customer_outstanding)} hint={d.supplier_outstanding !== undefined ? `Supplier payable ${moneyShort(d.supplier_outstanding)}` : undefined} />}
          </div>
          <div className="grid gap-4 lg:grid-cols-3">
            <Card title="Sales – last 14 days" className="lg:col-span-2">
              <div className="h-56">
                <ResponsiveContainer>
                  <BarChart data={d.trend.map((t) => ({ ...t, total: Number(t.total), day: t.date.slice(8) }))}>
                    <CartesianGrid strokeDasharray="3 3" vertical={false} stroke="#eef0f3" />
                    <XAxis dataKey="day" tickLine={false} axisLine={false} fontSize={11} />
                    <YAxis tickFormatter={(v) => moneyShort(v).replace('₹', '')} tickLine={false} axisLine={false} fontSize={11} width={48} />
                    <Tooltip formatter={(v: number) => money(v)} labelFormatter={(_, p) => p?.[0]?.payload?.date} />
                    <Bar dataKey="total" fill="#0b6139" radius={[4, 4, 0, 0]} />
                  </BarChart>
                </ResponsiveContainer>
              </div>
            </Card>
            <Card title="Today's rates (per gram)" actions={<Link to="/rates" className="text-xs text-emerald-700 hover:underline">Update</Link>}>
              <div className="space-y-1.5 text-sm">
                {d.rates.map((r) => (
                  <div key={r.purity_id} className="flex justify-between">
                    <span className={r.metal_code === 'gold' ? 'font-medium text-gold-700' : 'font-medium text-silver-600'}>{r.metal_code === 'gold' ? 'Gold' : 'Silver'} {r.label}</span>
                    <span className="num">{money(r.sell?.rate_per_gram)} <span className="text-xs text-slate-400">buy {money(r.buy?.rate_per_gram)}</span></span>
                  </div>
                ))}
              </div>
              {d.payments_today && d.payments_today.length > 0 && (
                <div className="mt-4 border-t border-slate-100 pt-3">
                  <div className="mb-1 text-xs font-semibold uppercase text-slate-500">Collections today</div>
                  {d.payments_today.map((p) => <div key={p.method} className="flex justify-between text-sm"><span>{label(p.method)}</span><span className="num">{money(p.net)}</span></div>)}
                </div>
              )}
            </Card>
          </div>
          <div className="grid gap-4 lg:grid-cols-3">
            <Card title="Recent bills" className="lg:col-span-2" bodyClass="p-0">
              <table className="w-full text-sm">
                <tbody className="divide-y divide-slate-100">
                  {d.recent.map((r) => (
                    <tr key={r.id} className="cursor-pointer hover:bg-slate-50" onClick={() => nav(`/sales/${r.id}`)}>
                      <td className="px-4 py-2 font-medium">{r.invoice_number}</td><td className="px-2">{r.customer ?? 'Walk-in'}</td>
                      <td className="px-2 text-xs text-slate-500">{dateTime(r.finalized_at)}</td><td className="px-2"><StatusBadge status={r.status} /></td>
                      <td className="num px-4 text-right font-medium">{money(r.invoice_total)}</td>
                    </tr>
                  ))}
                  {!d.recent.length && <tr><td className="px-4 py-6 text-center text-slate-400">No bills yet today</td></tr>}
                </tbody>
              </table>
            </Card>
            <Card title="Top products (30 days)">
              <div className="space-y-2 text-sm">
                {d.top_products.map((t) => <div key={t.name} className="flex justify-between"><span className="truncate">{t.name}</span><span className="num">{money(t.total)}</span></div>)}
                {!d.top_products.length && <div className="text-slate-400">No sales yet</div>}
              </div>
              {d.low_stock_count > 0 && <Link to="/reports?r=inventory.low_stock" className="mt-4 flex items-center gap-2 rounded-md bg-red-50 px-3 py-2 text-sm text-red-700"><AlertTriangle className="size-4" />{d.low_stock_count} product(s) below reorder level</Link>}
            </Card>
          </div>
        </div>
      )}
    </div>
  );
}
