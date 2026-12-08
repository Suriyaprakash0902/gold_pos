import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { ArrowRight, Check, Plus, Send, Trash2, Truck, X } from 'lucide-react';
import { useMemo, useState } from 'react';
import { toast } from 'sonner';
import { DataTable, type Col } from '@/components/DataTable';
import { SearchSelect } from '@/components/SearchSelect';
import { Button, Dialog, Field, Input, NumInput, PageHeader, Segmented, Select, StatusBadge, Textarea } from '@/components/ui';
import { errMsg, get, newIdemKey, post } from '@/lib/api';
import { cn, dateTime, grams } from '@/lib/format';
import { useCan, useSession } from '@/store/session';

type T = { id: number; transfer_number: string; status: string; from_location_id: number; to_location_id: number; from_location: { name: string }; to_location: { name: string }; items_count: number; creator: { name: string }; created_at: string };
type TD = T & { notes: string | null; rejection_reason: string | null; items: { id: number; product: { name: string }; tag: { tag_number: string } | null; quantity: string; net_weight: string; gross_weight: string }[];
  requested_at: string | null; approved_at: string | null; dispatched_at: string | null; received_at: string | null; approver: { name: string } | null; dispatcher: { name: string } | null; receiver: { name: string } | null };

export default function Transfers() {
  const can = useCan();
  const [dir, setDir] = useState<'' | 'incoming' | 'outgoing'>('');
  const [status, setStatus] = useState('');
  const [creating, setCreating] = useState(false);
  const [openId, setOpenId] = useState<number | null>(null);
  const cols: Col<T>[] = [
    { header: 'Transfer', cell: ({ row: { original: r } }) => <b>{r.transfer_number}</b> },
    { header: 'Route', cell: ({ row: { original: r } }) => <span className="flex items-center gap-1.5">{r.from_location?.name}<ArrowRight className="size-3.5 text-slate-400" />{r.to_location?.name}</span> },
    { header: 'Items', align: 'right', cell: ({ row: { original: r } }) => r.items_count },
    { header: 'Created', cell: ({ row: { original: r } }) => <span className="text-xs">{r.creator?.name} · {dateTime(r.created_at)}</span> },
    { header: 'Status', cell: ({ row: { original: r } }) => <StatusBadge status={r.status} /> },
  ];
  return (
    <div className="p-4 lg:p-6">
      <PageHeader title="Stock Transfers" subtitle="Move stock between your locations: request → approve → dispatch → receive."
        actions={can('inventory.transfer') && <Button onClick={() => setCreating(true)} icon={<Plus className="size-4" />}>New transfer</Button>} />
      <DataTable<T> endpoint="/stock-transfers" columns={cols} params={{ direction: dir, status }} onRowClick={(r) => setOpenId(r.id)} toolbar={<>
        <Segmented size="sm" value={dir} onChange={setDir} options={[{ value: '', label: 'All' }, { value: 'incoming', label: 'Incoming' }, { value: 'outgoing', label: 'Outgoing' }]} />
        <Select className="w-40" value={status} onChange={(e) => setStatus(e.target.value)} placeholder="Any status">{['draft', 'requested', 'approved', 'in_transit', 'completed', 'rejected', 'cancelled'].map((s) => <option key={s} value={s}>{s.replace('_', ' ')}</option>)}</Select>
      </>} />
      <NewTransfer open={creating} onClose={() => setCreating(false)} />
      <TransferDetail id={openId} onClose={() => setOpenId(null)} />
    </div>
  );
}

type Row = { key: string; product_tag_id?: number; tag_number?: string; product_id?: number; name: string; stock_net?: string; net_weight: string; gross_weight: string; quantity: string };
function NewTransfer({ open, onClose }: { open: boolean; onClose: () => void }) {
  const me = useSession((s) => s.me);
  const cur = useSession((s) => s.locationId);
  const qc = useQueryClient();
  const [to, setTo] = useState<number | ''>('');
  const [rows, setRows] = useState<Row[]>([]);
  const [notes, setNotes] = useState('');
  const key = useMemo(() => newIdemKey(), [open]); // eslint-disable-line react-hooks/exhaustive-deps
  const dests = (me?.locations ?? []).filter((l) => l.id !== cur);
  const scan = async (code: string) => {
    try {
      const r = await get<{ data: { tag?: { id: number; tag_number: string; net_weight: string; gross_weight: string }; product: { name: string } } }>('/products/lookup', { code });
      if (!r.data.tag) throw new Error('Scan a tag, or add bulk products from the search');
      if (rows.some((x) => x.product_tag_id === r.data.tag!.id)) return;
      setRows([...rows, { key: newIdemKey(), product_tag_id: r.data.tag.id, tag_number: r.data.tag.tag_number, name: r.data.product.name, net_weight: r.data.tag.net_weight, gross_weight: r.data.tag.gross_weight, quantity: '1' }]);
    } catch (e) { toast.error(errMsg(e)); }
  };
  const m = useMutation({
    mutationFn: (submit: boolean) => post<{ message: string }>('/stock-transfers', { to_location_id: to, notes, submit, reason: notes || 'Stock transfer',
      items: rows.map((r) => r.product_tag_id ? { product_tag_id: r.product_tag_id } : { product_id: r.product_id, net_weight: r.net_weight, gross_weight: r.gross_weight || r.net_weight, quantity: r.quantity }) }, key),
    onSuccess: (r) => { toast.success(r.message); qc.invalidateQueries({ queryKey: ['table'] }); setRows([]); setNotes(''); onClose(); },
    onError: (e) => toast.error(errMsg(e)),
  });
  return (
    <Dialog open={open} onOpenChange={(o) => !o && onClose()} size="lg" title="New stock transfer"
      footer={<><Button variant="ghost" onClick={onClose}>Cancel</Button><Button variant="outline" disabled={!to || !rows.length} loading={m.isPending && m.variables === false} onClick={() => m.mutate(false)}>Save draft</Button>
        <Button disabled={!to || !rows.length} loading={m.isPending && m.variables === true} onClick={() => m.mutate(true)} icon={<Send className="size-4" />}>Send for approval</Button></>}>
      <div className="space-y-3">
        <Field label="To location" required><Select value={to} onChange={(e) => setTo(Number(e.target.value) || '')} placeholder="Select destination">{dests.map((l) => <option key={l.id} value={l.id}>{l.name}</option>)}</Select></Field>
        <div className="flex gap-2">
          <Input className="w-56" placeholder="Scan tag + Enter" onKeyDown={(e) => { if (e.key === 'Enter') { scan((e.target as HTMLInputElement).value); (e.target as HTMLInputElement).value = ''; } }} />
          <div className="flex-1"><SearchSelect<{ id: number; name: string; stock_net: string; stock_type: string }> endpoint="/products" params={{ stock_type: 'bulk', in_stock: 1 }} value={null} clearable={false} placeholder="Add bulk product…"
            onChange={(p) => p && setRows([...rows, { key: newIdemKey(), product_id: p.id, name: p.name, stock_net: p.stock_net, net_weight: '', gross_weight: '', quantity: '1' }])}
            render={(p) => <span>{p.name} <span className="text-xs text-slate-500">{grams(p.stock_net)} available</span></span>} /></div>
        </div>
        <div className="divide-y divide-slate-100 rounded-md border border-slate-200">
          {rows.map((r) => (
            <div key={r.key} className="flex items-center gap-3 px-3 py-2 text-sm">
              <div className="flex-1">{r.name}{r.tag_number && <span className="text-xs text-slate-500"> · {r.tag_number}</span>}</div>
              {r.product_tag_id ? <span className="num">{grams(r.net_weight)}</span> : <>
                <div className="w-28"><NumInput className="h-8" suffix="g" placeholder={`max ${r.stock_net}`} value={r.net_weight} onChange={(e) => setRows(rows.map((x) => x.key === r.key ? { ...x, net_weight: e.target.value } : x))} /></div>
                <div className="w-20"><NumInput className="h-8" suffix="pc" value={r.quantity} onChange={(e) => setRows(rows.map((x) => x.key === r.key ? { ...x, quantity: e.target.value } : x))} /></div></>}
              <button onClick={() => setRows(rows.filter((x) => x.key !== r.key))} className="text-slate-400 hover:text-red-600" aria-label="Remove"><Trash2 className="size-4" /></button>
            </div>
          ))}
          {!rows.length && <div className="px-3 py-6 text-center text-sm text-slate-400">Scan tags or add bulk products</div>}
        </div>
        <Field label="Notes / reason"><Textarea value={notes} onChange={(e) => setNotes(e.target.value)} /></Field>
      </div>
    </Dialog>
  );
}

function TransferDetail({ id, onClose }: { id: number | null; onClose: () => void }) {
  const qc = useQueryClient();
  const can = useCan();
  const me = useSession((s) => s.me);
  const cur = useSession((s) => s.locationId);
  const [cancelReason, setCancelReason] = useState<string | null>(null);
  const q = useQuery({ queryKey: ['transfer', id], queryFn: () => get<{ data: TD }>(`/stock-transfers/${id}`).then((r) => r.data), enabled: !!id });
  const t = q.data;
  const act = useMutation({
    mutationFn: (a: string) => post<{ message: string }>(`/stock-transfers/${id}/${a}`, a === 'cancel' ? { reason: cancelReason } : {}),
    onSuccess: (r) => { toast.success(r.message); setCancelReason(null); qc.invalidateQueries({ queryKey: ['transfer', id] }); qc.invalidateQueries({ queryKey: ['table'] }); },
    onError: (e) => toast.error(errMsg(e)),
  });
  const atSource = t && t.from_location_id === cur;
  const atDest = t && t.to_location_id === cur && me?.locations?.some((l) => l.id === t.to_location_id);
  const steps = [
    { k: 'requested', label: 'Requested', at: t?.requested_at, by: t?.creator?.name }, { k: 'approved', label: 'Approved', at: t?.approved_at, by: t?.approver?.name },
    { k: 'in_transit', label: 'Dispatched', at: t?.dispatched_at, by: t?.dispatcher?.name }, { k: 'completed', label: 'Received', at: t?.received_at, by: t?.receiver?.name },
  ];
  return (
    <Dialog open={!!id} onOpenChange={(o) => !o && onClose()} size="lg" title={<span className="flex items-center gap-2">{t?.transfer_number}<StatusBadge status={t?.status} /></span>}
      description={t && `${t.from_location?.name} → ${t.to_location?.name}`}
      footer={t && can('inventory.transfer') && <>
        {['draft', 'requested', 'approved', 'in_transit'].includes(t.status) && atSource && <Button variant="ghost" className="mr-auto text-red-600" onClick={() => setCancelReason('')} icon={<X className="size-4" />}>Cancel transfer</Button>}
        {t.status === 'draft' && atSource && <Button loading={act.isPending} onClick={() => act.mutate('submit')} icon={<Send className="size-4" />}>Send for approval</Button>}
        {t.status === 'requested' && <span className="text-sm text-amber-700">Waiting for approval (see Approvals)</span>}
        {t.status === 'approved' && atSource && <Button loading={act.isPending} onClick={() => act.mutate('dispatch')} icon={<Truck className="size-4" />}>Dispatch</Button>}
        {t.status === 'in_transit' && (atDest ? <Button loading={act.isPending} onClick={() => act.mutate('receive')} icon={<Check className="size-4" />}>Receive stock</Button> : <span className="text-sm text-slate-500">Switch to {t.to_location?.name} to receive</span>)}
      </>}>
      {t && (
        <div className="space-y-4">
          <ol className="grid grid-cols-4 gap-2">
            {steps.map((s) => (
              <li key={s.k} className={cn('rounded-md border px-2 py-1.5 text-xs', s.at ? 'border-emerald-200 bg-emerald-50' : 'border-slate-200 text-slate-400')}>
                <div className="font-semibold">{s.label}</div>{s.at && <div>{s.by} · {dateTime(s.at)}</div>}
              </li>
            ))}
          </ol>
          {t.rejection_reason && <div className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">{t.status === 'cancelled' ? 'Cancelled' : 'Rejected'}: {t.rejection_reason}</div>}
          <table className="w-full text-sm">
            <thead className="text-xs uppercase text-slate-500"><tr><th className="text-left">Item</th><th className="text-right">Qty</th><th className="text-right">Gross</th><th className="text-right">Net</th></tr></thead>
            <tbody className="divide-y divide-slate-100">{t.items.map((i) => <tr key={i.id}><td className="py-1.5">{i.product?.name}{i.tag && <span className="text-xs text-slate-500"> · {i.tag.tag_number}</span>}</td><td className="num text-right">{Number(i.quantity)}</td><td className="num text-right">{grams(i.gross_weight)}</td><td className="num text-right">{grams(i.net_weight)}</td></tr>)}</tbody>
          </table>
          {cancelReason !== null && (
            <div className="space-y-2 rounded-md bg-red-50 p-3">
              <Field label="Cancellation reason" required><Textarea value={cancelReason} onChange={(e) => setCancelReason(e.target.value)} /></Field>
              <Button variant="danger" size="sm" disabled={cancelReason.trim().length < 3} loading={act.isPending} onClick={() => act.mutate('cancel')}>Confirm cancellation</Button>
            </div>
          )}
        </div>
      )}
    </Dialog>
  );
}
