import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { ClipboardList, Plus, Trash2 } from 'lucide-react';
import { useMemo, useState } from 'react';
import { toast } from 'sonner';
import { DataTable, type Col } from '@/components/DataTable';
import { SearchSelect } from '@/components/SearchSelect';
import { Badge, Button, Card, Dialog, Empty, Field, Input, NumInput, PageHeader, Segmented, Select, Skeleton, StatusBadge, Tabs, Textarea, Toggle } from '@/components/ui';
import { errMsg, get, newIdemKey, post } from '@/lib/api';
import { dateTime, grams, label, money, monthStart, today } from '@/lib/format';
import { useCan, useSession } from '@/store/session';

type Summary = { group: string; rows: Record<string, string>[]; old_metal: { metal: string; batches: number; net_weight: string; fine_weight: string }[]; in_transit_tags: number };

export default function Inventory() {
  const can = useCan();
  const [tab, setTab] = useState('summary');
  return (
    <div className="p-4 lg:p-6">
      <PageHeader title="Inventory" subtitle="Weight-wise stock at this location. Every change is recorded in the movement ledger." />
      <Tabs value={tab} onValueChange={setTab} tabs={[
        { value: 'summary', label: 'Stock summary' }, { value: 'movements', label: 'Movements' }, { value: 'aging', label: 'Aging' },
        { value: 'adjustments', label: 'Adjustments' }, ...(can('inventory.stock_count') ? [{ value: 'counts', label: 'Stock count' }] : []), { value: 'inspection', label: 'Returns inspection' },
      ]} />
      {tab === 'summary' && <SummaryTab />}
      {tab === 'movements' && <MovementsTab />}
      {tab === 'aging' && <AgingTab />}
      {tab === 'adjustments' && <AdjustmentsTab />}
      {tab === 'counts' && <CountsTab />}
      {tab === 'inspection' && <InspectionTab />}
    </div>
  );
}

function SummaryTab() {
  const [group, setGroup] = useState<'purity' | 'category' | 'product' | 'location'>('purity');
  const [all, setAll] = useState(false);
  const me = useSession((s) => s.me);
  const q = useQuery({ queryKey: ['inv-summary', group, all], queryFn: () => get<{ data: Summary }>('/inventory', { group, location_ids: all ? me?.locations?.map((l) => l.id).join(',') : undefined }).then((r) => r.data) });
  const d = q.data;
  const cols = d?.rows[0] ? Object.keys(d.rows[0]).filter((c) => c !== 'product_id') : [];
  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center gap-3">
        <Segmented value={group} onChange={setGroup} options={[{ value: 'purity', label: 'By purity' }, { value: 'category', label: 'By category' }, { value: 'product', label: 'By product' }, { value: 'location', label: 'By location' }]} />
        {(me?.locations?.length ?? 0) > 1 && <Toggle checked={all} onChange={setAll} label="All my locations" />}
      </div>
      {q.isLoading ? <Skeleton className="h-48" /> : (
        <div className="card overflow-x-auto">
          <table className="w-full text-sm">
            <thead className="bg-slate-50 text-xs uppercase text-slate-500"><tr>{cols.map((c) => <th key={c} className={`px-3 py-2 ${['quantity', 'gross_weight', 'net_weight', 'fine_weight', 'cost_amount'].includes(c) ? 'text-right' : 'text-left'}`}>{label(c)}</th>)}</tr></thead>
            <tbody className="divide-y divide-slate-100">
              {d?.rows.map((r, i) => <tr key={i}>{cols.map((c) => <td key={c} className={`px-3 py-2 ${['quantity', 'gross_weight', 'net_weight', 'fine_weight', 'cost_amount'].includes(c) ? 'num text-right' : ''}`}>
                {c.endsWith('weight') ? grams(r[c]) : c === 'cost_amount' ? money(r[c]) : c === 'quantity' ? Number(r[c]) : r[c]}</td>)}</tr>)}
            </tbody>
          </table>
          {!d?.rows.length && <Empty title="No stock at this location" />}
        </div>
      )}
      <div className="grid gap-3 sm:grid-cols-3">
        {d?.old_metal.map((o) => <Card key={o.metal} title={`Old ${o.metal} (separate)`}><div className="num text-lg font-semibold">{grams(o.net_weight)}</div><div className="text-xs text-slate-500">Fine {grams(o.fine_weight)} · {o.batches} batches</div></Card>)}
        {!!d?.in_transit_tags && <Card title="In transit"><div className="text-lg font-semibold">{d.in_transit_tags} tagged items</div></Card>}
      </div>
    </div>
  );
}

type Mv = { id: number; created_at: string; movement_type: string; stock_bucket: string; product: { name: string } | null; tag: { tag_number: string } | null; quantity: string; net_weight: string; fine_weight: string; cost_amount?: string; reference_type: string; creator: { name: string } | null; notes: string | null };
function MovementsTab() {
  const [type, setType] = useState('');
  const [from, setFrom] = useState(monthStart());
  const [to, setTo] = useState(today());
  const can = useCan();
  const cols: Col<Mv>[] = [
    { header: 'When', cell: ({ row: { original: r } }) => <span className="text-xs">{dateTime(r.created_at)}</span> },
    { header: 'Type', cell: ({ row: { original: r } }) => <div>{label(r.movement_type)}{r.stock_bucket !== 'available' && <Badge className="ml-1">{label(r.stock_bucket)}</Badge>}</div> },
    { header: 'Item', cell: ({ row: { original: r } }) => <div>{r.product?.name ?? 'Old metal'}{r.tag && <div className="text-xs text-slate-500">{r.tag.tag_number}</div>}</div> },
    { header: 'Qty', align: 'right', cell: ({ row: { original: r } }) => Number(r.quantity) },
    { header: 'Net', align: 'right', cell: ({ row: { original: r } }) => <span className={Number(r.net_weight) < 0 ? 'text-red-600' : 'text-emerald-700'}>{grams(r.net_weight)}</span> },
    { header: 'Fine', align: 'right', cell: ({ row: { original: r } }) => grams(r.fine_weight) },
    ...(can('products.view_cost') ? [{ header: 'Cost', align: 'right', cell: ({ row: { original: r } }) => money(r.cost_amount) } as Col<Mv>] : []),
    { header: 'By', cell: ({ row: { original: r } }) => <span className="text-xs">{r.creator?.name}</span> },
  ];
  return <DataTable<Mv> endpoint="/inventory/movements" columns={cols} params={{ movement_type: type, from, to }} toolbar={<>
    <Select className="w-44" value={type} onChange={(e) => setType(e.target.value)} placeholder="All movements">{['purchase_in', 'sale_out', 'sale_return', 'purchase_return', 'exchange_in', 'transfer_out', 'transfer_in', 'adjustment_in', 'adjustment_out', 'damage', 'inspection_release', 'opening'].map((t) => <option key={t} value={t}>{label(t)}</option>)}</Select>
    <Input type="date" className="w-36" value={from} onChange={(e) => setFrom(e.target.value)} /><Input type="date" className="w-36" value={to} onChange={(e) => setTo(e.target.value)} />
  </>} />;
}

function AgingTab() {
  const q = useQuery({ queryKey: ['aging'], queryFn: () => get<{ data: { metal: string; bucket: string; items: number; net_weight: string }[] }>('/inventory/aging').then((r) => r.data) });
  const buckets = ['0-30', '31-90', '91-180', '181-365', '365+'];
  const metals = [...new Set((q.data ?? []).map((r) => r.metal))];
  return (
    <div className="card overflow-x-auto">
      <table className="w-full text-sm">
        <thead className="bg-slate-50 text-xs uppercase text-slate-500"><tr><th className="px-3 py-2 text-left">Metal</th>{buckets.map((b) => <th key={b} className="px-3 py-2 text-right">{b} days</th>)}</tr></thead>
        <tbody>{metals.map((m) => <tr key={m} className="border-t border-slate-100"><td className="px-3 py-2 font-medium">{m}</td>{buckets.map((b) => { const r = q.data?.find((x) => x.metal === m && x.bucket === b); return <td key={b} className="num px-3 py-2 text-right">{r ? <>{r.items} pcs<div className="text-xs text-slate-500">{grams(r.net_weight)}</div></> : '—'}</td>; })}</tr>)}</tbody>
      </table>
      {!metals.length && <Empty title="No tagged stock" />}
    </div>
  );
}

type Adj = { id: number; adjustment_number: string; adjustment_type: string; status: string; reason: string; items_count: number; requester: { name: string }; approver: { name: string } | null; created_at: string; decision_note: string | null };
function AdjustmentsTab() {
  const can = useCan();
  const [open, setOpen] = useState(false);
  const [status, setStatus] = useState('');
  const cols: Col<Adj>[] = [
    { header: 'Number', cell: ({ row: { original: r } }) => <b>{r.adjustment_number}</b> },
    { header: 'Type', cell: ({ row: { original: r } }) => label(r.adjustment_type) },
    { header: 'Reason', cell: ({ row: { original: r } }) => <span className="text-sm">{r.reason}</span> },
    { header: 'Items', align: 'right', cell: ({ row: { original: r } }) => r.items_count },
    { header: 'Requested', cell: ({ row: { original: r } }) => <span className="text-xs">{r.requester?.name} · {dateTime(r.created_at)}</span> },
    { header: 'Decided by', cell: ({ row: { original: r } }) => <span className="text-xs">{r.approver?.name}{r.decision_note && ` – ${r.decision_note}`}</span> },
    { header: 'Status', cell: ({ row: { original: r } }) => <StatusBadge status={r.status} /> },
  ];
  return (
    <>
      <DataTable<Adj> endpoint="/stock-adjustments" columns={cols} params={{ status }} toolbar={<>
        <Select className="w-40" value={status} onChange={(e) => setStatus(e.target.value)} placeholder="All">{['pending', 'approved', 'rejected'].map((s) => <option key={s} value={s}>{label(s)}</option>)}</Select>
        <div className="flex-1" />{can('inventory.adjust') && <Button size="sm" onClick={() => setOpen(true)} icon={<Plus className="size-4" />}>Request adjustment</Button>}
      </>} />
      <AdjustmentDialog open={open} onClose={() => setOpen(false)} />
    </>
  );
}

type PRow = { id: number; name: string; sku: string; stock_type: string; stock_net?: string };
type ARow = { key: string; product: PRow | null; product_tag_id?: number; tag_number?: string; gross_weight: string; net_weight: string; quantity: string; cost_amount: string; huid?: string };
function AdjustmentDialog({ open, onClose }: { open: boolean; onClose: () => void }) {
  const can = useCan();
  const qc = useQueryClient();
  const [type, setType] = useState<'loss' | 'damage' | 'gain' | 'opening'>('loss');
  const [reason, setReason] = useState('');
  const [rows, setRows] = useState<ARow[]>([]);
  const [auto, setAuto] = useState(false);
  const key = useMemo(() => newIdemKey(), [open]); // eslint-disable-line react-hooks/exhaustive-deps
  const out = type === 'loss' || type === 'damage';
  const set = (k: string, p: Partial<ARow>) => setRows(rows.map((r) => (r.key === k ? { ...r, ...p } : r)));
  const addTag = async (code: string) => {
    try {
      const r = await get<{ data: { type: string; tag?: { id: number; tag_number: string; net_weight: string }; product: PRow } }>('/products/lookup', { code });
      if (!r.data.tag) throw new Error('Not a tag');
      setRows([...rows, { key: newIdemKey(), product: r.data.product, product_tag_id: r.data.tag.id, tag_number: r.data.tag.tag_number, gross_weight: '', net_weight: r.data.tag.net_weight, quantity: '1', cost_amount: '' }]);
    } catch (e) { toast.error(errMsg(e)); }
  };
  const m = useMutation({
    mutationFn: () => post<{ message: string }>('/stock-adjustments', {
      adjustment_type: type, reason, auto_approve: auto,
      items: rows.map((r) => r.product_tag_id ? { product_tag_id: r.product_tag_id } : { product_id: r.product?.id, gross_weight: r.gross_weight || r.net_weight, net_weight: r.net_weight || r.gross_weight, quantity: r.quantity, cost_amount: r.cost_amount || undefined, tag_number: r.tag_number, huid: r.huid }),
    }, key),
    onSuccess: (r) => { toast.success(r.message); qc.invalidateQueries({ queryKey: ['table'] }); setRows([]); setReason(''); onClose(); },
    onError: (e) => toast.error(errMsg(e)),
  });
  return (
    <Dialog open={open} onOpenChange={(o) => !o && onClose()} size="lg" title="Request stock adjustment" description="Adjustments never edit stock directly – they go through approval and create ledger entries."
      footer={<><Button variant="ghost" onClick={onClose}>Cancel</Button><Button disabled={!rows.length || reason.trim().length < 5} loading={m.isPending} onClick={() => m.mutate()}>{auto ? 'Apply now' : 'Send for approval'}</Button></>}>
      <div className="space-y-3">
        <Segmented value={type} onChange={(v) => { setType(v); setRows([]); }} options={[{ value: 'loss', label: 'Loss' }, { value: 'damage', label: 'Damage' }, { value: 'gain', label: 'Gain / found' }, { value: 'opening', label: 'Opening stock' }]} />
        <div className="flex gap-2">
          <div className="flex-1"><SearchSelect<PRow> endpoint="/products" value={null} placeholder="Add product…" clearable={false}
            onChange={(p) => p && setRows([...rows, { key: newIdemKey(), product: p, gross_weight: '', net_weight: '', quantity: '1', cost_amount: '' }])}
            render={(p) => <span>{p.name} <span className="text-xs text-slate-500">{p.sku} · {p.stock_type}</span></span>} /></div>
          {out && <Input className="w-48" placeholder="Scan tag + Enter" onKeyDown={(e) => { if (e.key === 'Enter') { addTag((e.target as HTMLInputElement).value); (e.target as HTMLInputElement).value = ''; } }} />}
        </div>
        {rows.map((r) => (
          <div key={r.key} className="grid grid-cols-2 items-end gap-2 rounded-md border border-slate-200 p-2 sm:grid-cols-6">
            <div className="col-span-2 text-sm font-medium">{r.product?.name}{r.tag_number && <div className="text-xs text-slate-500">Tag {r.tag_number}</div>}</div>
            {r.product_tag_id ? <div className="col-span-3 num text-sm">{grams(r.net_weight)}</div> : <>
              {!out && r.product?.stock_type === 'tagged' && <Field label="New tag no."><Input value={r.tag_number ?? ''} onChange={(e) => set(r.key, { tag_number: e.target.value })} /></Field>}
              <Field label="Gross g"><NumInput value={r.gross_weight} onChange={(e) => set(r.key, { gross_weight: e.target.value })} /></Field>
              <Field label="Net g"><NumInput value={r.net_weight} onChange={(e) => set(r.key, { net_weight: e.target.value })} /></Field>
              {!out ? <Field label="Cost ₹"><NumInput value={r.cost_amount} onChange={(e) => set(r.key, { cost_amount: e.target.value })} /></Field> : <Field label="Qty"><NumInput value={r.quantity} onChange={(e) => set(r.key, { quantity: e.target.value })} /></Field>}
            </>}
            <Button size="xs" variant="ghost" className="text-red-600" onClick={() => setRows(rows.filter((x) => x.key !== r.key))} aria-label="Remove"><Trash2 className="size-3.5" /></Button>
          </div>
        ))}
        <Field label="Reason" required><Textarea value={reason} onChange={(e) => setReason(e.target.value)} placeholder="What happened? (min 5 characters)" /></Field>
        {can('inventory.approve_adjustment') && <Toggle checked={auto} onChange={setAuto} label="I am authorised – apply immediately without a second approver" />}
      </div>
    </Dialog>
  );
}

type Count = { id: number; count_number: string; status: string; items_count: number; creator: { name: string }; created_at: string };
type CountDetail = { id: number; count_number: string; status: string; items: { id: number; product_id: number; product: { name: string; sku: string; stock_type: string }; system_quantity: string; system_net_weight: string; counted_quantity: string | null; counted_net_weight: string | null }[] };
function CountsTab() {
  const qc = useQueryClient();
  const [openId, setOpenId] = useState<number | null>(null);
  const start = useMutation({ mutationFn: () => post<{ data: { id: number } }>('/stock-counts', {}), onSuccess: (r) => { qc.invalidateQueries({ queryKey: ['table'] }); setOpenId(r.data.id); }, onError: (e) => toast.error(errMsg(e)) });
  const cols: Col<Count>[] = [
    { header: 'Count', cell: ({ row: { original: r } }) => <b>{r.count_number}</b> }, { header: 'Lines', align: 'right', cell: ({ row: { original: r } }) => r.items_count },
    { header: 'Started', cell: ({ row: { original: r } }) => <span className="text-xs">{r.creator?.name} · {dateTime(r.created_at)}</span> }, { header: 'Status', cell: ({ row: { original: r } }) => <StatusBadge status={r.status} /> },
  ];
  return (
    <>
      <DataTable<Count> endpoint="/stock-counts" columns={cols} onRowClick={(r) => setOpenId(r.id)} toolbar={<><div className="flex-1" /><Button size="sm" loading={start.isPending} onClick={() => start.mutate()} icon={<ClipboardList className="size-4" />}>Start physical count</Button></>} />
      <CountDialog id={openId} onClose={() => setOpenId(null)} />
    </>
  );
}

function CountDialog({ id, onClose }: { id: number | null; onClose: () => void }) {
  const qc = useQueryClient();
  const q = useQuery({ queryKey: ['count', id], queryFn: () => get<{ data: CountDetail }>(`/stock-counts/${id}`).then((r) => r.data), enabled: !!id });
  const [vals, setVals] = useState<Record<number, { q?: string; w?: string }>>({});
  const c = q.data;
  const rec = useMutation({ mutationFn: () => post(`/stock-counts/${id}/record`, { rows: Object.entries(vals).map(([pid, v]) => ({ product_id: Number(pid), counted_quantity: v.q, counted_net_weight: v.w })) }), onSuccess: () => { toast.success('Counts saved'); qc.invalidateQueries({ queryKey: ['count', id] }); }, onError: (e) => toast.error(errMsg(e)) });
  const sub = useMutation({ mutationFn: () => post(`/stock-counts/${id}/submit`), onSuccess: () => { toast.success('Submitted for approval'); qc.invalidateQueries({ queryKey: ['table'] }); onClose(); }, onError: (e) => toast.error(errMsg(e)) });
  const editable = c?.status === 'open';
  return (
    <Dialog open={!!id} onOpenChange={(o) => !o && onClose()} size="xl" title={`Stock count ${c?.count_number ?? ''}`} description="Enter what you physically find. Variances are reviewed by a manager; corrections are then raised as adjustments."
      footer={editable ? <><Button variant="outline" loading={rec.isPending} onClick={() => rec.mutate()}>Save counts</Button><Button loading={sub.isPending} onClick={() => sub.mutate()}>Submit for approval</Button></> : <StatusBadge status={c?.status} />}>
      <table className="w-full text-sm">
        <thead className="text-xs uppercase text-slate-500"><tr><th className="text-left">Product</th><th className="text-right">System qty</th><th className="text-right">System net</th><th className="w-28 text-right">Counted qty</th><th className="w-32 text-right">Counted net</th><th className="text-right">Variance</th></tr></thead>
        <tbody className="divide-y divide-slate-100">
          {c?.items.map((i) => {
            const w = vals[i.product_id]?.w ?? i.counted_net_weight ?? '';
            const v = w === '' ? null : Number(w) - Number(i.system_net_weight);
            return (
              <tr key={i.id}>
                <td className="py-1.5">{i.product.name}<div className="text-xs text-slate-500">{i.product.sku}</div></td>
                <td className="num text-right">{Number(i.system_quantity)}</td><td className="num text-right">{grams(i.system_net_weight)}</td>
                <td><NumInput className="h-8" disabled={!editable} value={vals[i.product_id]?.q ?? i.counted_quantity ?? ''} onChange={(e) => setVals({ ...vals, [i.product_id]: { ...vals[i.product_id], q: e.target.value } })} /></td>
                <td><NumInput className="h-8" disabled={!editable} value={w} onChange={(e) => setVals({ ...vals, [i.product_id]: { ...vals[i.product_id], w: e.target.value } })} /></td>
                <td className={`num text-right ${v === null ? '' : v === 0 ? 'text-emerald-700' : 'font-semibold text-red-600'}`}>{v === null ? '—' : grams(v)}</td>
              </tr>
            );
          })}
        </tbody>
      </table>
    </Dialog>
  );
}

type Insp = { id: number; quantity: string; net_weight: string; sale_item: { item_name: string } | null; sale_return: { return_number: string; created_at: string } | null };
function InspectionTab() {
  const qc = useQueryClient();
  const can = useCan();
  const q = useQuery({ queryKey: ['inspection'], queryFn: () => get<{ data: Insp[] }>('/sales/returns/inspection').then((r) => r.data) });
  const m = useMutation({ mutationFn: (v: { id: number; result: string }) => post(`/sales/returns/items/${v.id}/inspect`, { result: v.result }), onSuccess: () => { toast.success('Updated'); qc.invalidateQueries({ queryKey: ['inspection'] }); }, onError: (e) => toast.error(errMsg(e)) });
  return (
    <div className="card divide-y divide-slate-100">
      {(q.data ?? []).map((i) => (
        <div key={i.id} className="flex items-center justify-between gap-3 px-4 py-3 text-sm">
          <div><div className="font-medium">{i.sale_item?.item_name}</div><div className="text-xs text-slate-500">{i.sale_return?.return_number} · {grams(i.net_weight)} · {dateTime(i.sale_return?.created_at)}</div></div>
          {can('inventory.adjust') && <div className="flex gap-2"><Button size="sm" variant="outline" className="text-red-600" onClick={() => m.mutate({ id: i.id, result: 'damaged' })}>Damaged</Button><Button size="sm" onClick={() => m.mutate({ id: i.id, result: 'sellable' })}>Back to stock</Button></div>}
        </div>
      ))}
      {!q.data?.length && <Empty title="No returned items waiting for inspection" />}
    </div>
  );
}
