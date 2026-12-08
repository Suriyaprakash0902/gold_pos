import { useMutation, useQuery } from '@tanstack/react-query';
import { Download, Printer, Timer } from 'lucide-react';
import { useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { Bar, BarChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';
import { toast } from 'sonner';
import { Button, Card, Empty, Field, Input, Select, Skeleton } from '@/components/ui';
import { download, errMsg, get } from '@/lib/api';
import { cn, label, money, monthStart, num, today } from '@/lib/format';
import { useMasters } from '@/lib/hooks';
import { useSession } from '@/store/session';

type R = { key: string; label: string; group: string };
type Data = { title: string; from: string; to: string; columns: string[]; rows: Record<string, string>[]; totals: Record<string, string> };
const moneyCols = /(amount|total|taxable|tax|value|revenue|cogs|profit|discount|cost|cgst|sgst|igst|paid|balance|outstanding|due|credit|received|net$|returns|deductions|making|va_revenue|making_revenue|exchange_credit|purchases|sales|expenses)/;
const weightCols = /(weight|_fine|input_fine|output_fine|loss)$/;

export default function Reports() {
  const [sp, setSp] = useSearchParams();
  const me = useSession((s) => s.me);
  const masters = useMasters();
  const list = useQuery({ queryKey: ['reports'], queryFn: () => get<{ data: { reports: R[]; can_export: boolean } }>('/reports').then((r) => r.data) });
  const key = sp.get('r') ?? list.data?.reports[0]?.key;
  const [f, setF] = useState({ from: monthStart(), to: today(), metal_id: '', location_ids: '' });
  const q = useQuery({ queryKey: ['report', key, f], queryFn: () => get<{ data: Data }>(`/reports/${key}`, f).then((r) => r.data), enabled: !!key });
  const bg = useMutation({ mutationFn: () => get<{ message: string }>(`/reports/${key}/export`, { ...f, background: 1 }), onSuccess: (r) => toast.success(r.message), onError: (e) => toast.error(errMsg(e)) });
  const groups = (list.data?.reports ?? []).reduce<Record<string, R[]>>((a, r) => ((a[r.group] ??= []).push(r), a), {});
  const d = q.data;
  const fmt = (c: string, v: string) => (v === null || v === undefined ? '' : c === 'margin_pct' || c === 'discount_pct' || c === 'recovery_pct' ? `${num(v)}%` : weightCols.test(c) ? num(v, 3) : moneyCols.test(c) && !isNaN(Number(v)) ? money(v, false) : v);
  const chartCol = d?.columns.find((c) => /^(total|net_revenue|gross_profit|amount|taxable|credit|net_weight)$/.test(c));
  const labelCol = d?.columns[0];
  return (
    <div className="flex h-full">
      <aside className="no-print hidden w-60 shrink-0 overflow-y-auto border-r border-slate-200 bg-white p-3 md:block">
        {Object.entries(groups).map(([g, rs]) => (
          <div key={g} className="mb-3">
            <div className="px-2 pb-1 text-[10px] font-semibold uppercase tracking-wider text-slate-400">{g}</div>
            {rs.map((r) => <button key={r.key} onClick={() => setSp({ r: r.key })} className={cn('block w-full rounded px-2 py-1 text-left text-sm', r.key === key ? 'bg-emerald-50 font-medium text-emerald-800' : 'text-slate-600 hover:bg-slate-50')}>{r.label}</button>)}
          </div>
        ))}
        {!list.isLoading && !list.data?.reports.length && <p className="p-2 text-sm text-slate-500">No report access.</p>}
      </aside>
      <div className="min-w-0 flex-1 overflow-y-auto p-4 lg:p-6">
        <div className="no-print mb-3 md:hidden"><Select value={key} onChange={(e) => setSp({ r: e.target.value })}>{list.data?.reports.map((r) => <option key={r.key} value={r.key}>{r.group} – {r.label}</option>)}</Select></div>
        <div className="no-print mb-4 flex flex-wrap items-end gap-2">
          <Field label="From"><Input type="date" value={f.from} onChange={(e) => setF({ ...f, from: e.target.value })} /></Field>
          <Field label="To"><Input type="date" value={f.to} onChange={(e) => setF({ ...f, to: e.target.value })} /></Field>
          <Field label="Metal"><Select value={f.metal_id} onChange={(e) => setF({ ...f, metal_id: e.target.value })} placeholder="All">{masters.data?.metals.map((m) => <option key={m.id} value={m.id}>{m.name}</option>)}</Select></Field>
          {(me?.locations?.length ?? 0) > 1 && <Field label="Locations"><Select value={f.location_ids} onChange={(e) => setF({ ...f, location_ids: e.target.value })} placeholder="All my locations">{me?.locations?.map((l) => <option key={l.id} value={l.id}>{l.name}</option>)}</Select></Field>}
          <div className="flex-1" />
          <Button variant="outline" onClick={() => window.print()} icon={<Printer className="size-4" />}>Print</Button>
          {list.data?.can_export && <>
            <Button variant="outline" onClick={() => download(`/reports/${key}/export`, f, `${key}.csv`).catch((e) => toast.error(errMsg(e)))} icon={<Download className="size-4" />}>Excel / CSV</Button>
            <Button variant="ghost" loading={bg.isPending} onClick={() => bg.mutate()} icon={<Timer className="size-4" />} title="For very large reports – you'll be notified">Background</Button>
          </>}
        </div>
        {q.isLoading ? <Skeleton className="h-80" /> : d && (
          <div className="space-y-4">
            <div><h1 className="text-xl font-semibold">{d.title}</h1><p className="text-sm text-slate-500">{d.from} to {d.to}</p></div>
            {chartCol && labelCol && d.rows.length > 1 && d.rows.length <= 60 && (
              <Card className="no-print"><div className="h-52"><ResponsiveContainer><BarChart data={d.rows.map((r) => ({ name: r[labelCol], v: Number(r[chartCol]) }))}>
                <CartesianGrid strokeDasharray="3 3" vertical={false} stroke="#eef0f3" /><XAxis dataKey="name" fontSize={10} tickLine={false} /><YAxis fontSize={10} tickLine={false} axisLine={false} width={60} />
                <Tooltip formatter={(v: number) => num(v)} /><Bar dataKey="v" name={label(chartCol)} fill="#c49a2c" radius={[3, 3, 0, 0]} /></BarChart></ResponsiveContainer></div></Card>
            )}
            <div className="card overflow-x-auto print-area">
              <table className="w-full text-sm">
                <thead className="bg-slate-50 text-xs uppercase text-slate-500"><tr>{d.columns.map((c) => <th key={c} className="whitespace-nowrap px-3 py-2 text-left">{label(c)}</th>)}</tr></thead>
                <tbody className="divide-y divide-slate-100">{d.rows.map((r, i) => <tr key={i}>{d.columns.map((c) => <td key={c} className={cn('px-3 py-1.5', !isNaN(Number(r[c])) && r[c] !== '' && r[c] !== null && 'num text-right')}>{fmt(c, r[c])}</td>)}</tr>)}</tbody>
                {Object.keys(d.totals).length > 0 && <tfoot className="border-t-2 border-slate-300 bg-slate-50 font-semibold"><tr>{d.columns.map((c, i) => <td key={c} className="num px-3 py-2 text-right">{i === 0 ? 'Total' : d.totals[c] !== undefined ? fmt(c, d.totals[c]) : ''}</td>)}</tr></tfoot>}
              </table>
              {!d.rows.length && <Empty title="No data for this period" />}
            </div>
          </div>
        )}
        {q.error && <div className="text-red-600">{errMsg(q.error)}</div>}
      </div>
    </div>
  );
}
