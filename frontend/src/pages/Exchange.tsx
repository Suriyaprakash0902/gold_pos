import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Plus } from 'lucide-react';
import { useMemo, useState } from 'react';
import { toast } from 'sonner';
import { blankEx, CustomerPicker, ExchangeEditor, exPayload, type Customer, type ExItem } from '@/components/billing';
import { DataTable, type Col } from '@/components/DataTable';
import { useDebounced } from '@/components/SearchSelect';
import { Button, Dialog, Field, Input, PageHeader, Select, StatusBadge, Tabs, Textarea } from '@/components/ui';
import { errMsg, newIdemKey, post } from '@/lib/api';
import { dateTime, grams, label, money, monthStart, today } from '@/lib/format';
import { useCan } from '@/store/session';

type Ex = { id: number; exchange_number: string; mode: string; status: string; customer: { name: string; mobile: string }; total_net_weight: string; total_fine_weight: string; credit_amount: string; available_credit: string; created_at: string; sale: { invoice_number: string } | null };
type Batch = { id: number; batch_number: string; status: string; description: string; metal: { name: string }; recoverable_weight: string; tested_fineness: string; fine_weight: string; output_fine_weight: string | null; cost_amount?: string; created_at: string };

const next: Record<string, string[]> = { received: ['tested', 'returned'], pending_testing: ['tested'], tested: ['approved', 'sent_for_melting', 'sold'], approved: ['sent_for_melting', 'sold'], sent_for_melting: ['refined', 'converted'], refined: ['converted', 'sold'] };

export default function Exchange() {
  const can = useCan();
  const qc = useQueryClient();
  const [tab, setTab] = useState('exchanges');
  const [creating, setCreating] = useState(false);
  const [status, setStatus] = useState('');
  const [from, setFrom] = useState(monthStart());
  const [to, setTo] = useState(today());
  const [settle, setSettle] = useState<Ex | null>(null);
  const [batch, setBatch] = useState<Batch | null>(null);

  const cols: Col<Ex>[] = [
    { header: 'Number', cell: ({ row: { original: r } }) => <div className="font-medium">{r.exchange_number}<div className="text-xs text-slate-500">{label(r.mode)}</div></div> },
    { header: 'Date', cell: ({ row: { original: r } }) => <span className="text-xs">{dateTime(r.created_at)}</span> },
    { header: 'Customer', cell: ({ row: { original: r } }) => <div>{r.customer?.name}<div className="text-xs text-slate-500">{r.customer?.mobile}</div></div> },
    { header: 'Net', align: 'right', cell: ({ row: { original: r } }) => grams(r.total_net_weight) },
    { header: 'Fine', align: 'right', cell: ({ row: { original: r } }) => grams(r.total_fine_weight) },
    { header: 'Credit', align: 'right', cell: ({ row: { original: r } }) => <b>{money(r.credit_amount)}</b> },
    { header: 'Unused', align: 'right', cell: ({ row: { original: r } }) => Number(r.available_credit) ? <span className="text-emerald-700">{money(r.available_credit)}</span> : '—' },
    { header: 'Status', cell: ({ row: { original: r } }) => <StatusBadge status={r.status} /> },
    { header: 'Bill', cell: ({ row: { original: r } }) => r.sale?.invoice_number ?? '' },
    { header: '', id: 'a', cell: ({ row: { original: r } }) => r.status === 'approved' && Number(r.available_credit) > 0 ? <Button size="xs" variant="outline" onClick={(e) => { e.stopPropagation(); setSettle(r); }}>Settle</Button> : null },
  ];
  const bcols: Col<Batch>[] = [
    { header: 'Batch', cell: ({ row: { original: r } }) => <div className="font-medium">{r.batch_number}<div className="text-xs text-slate-500">{r.description}</div></div> },
    { header: 'Metal', cell: ({ row: { original: r } }) => r.metal?.name },
    { header: 'Recoverable', align: 'right', cell: ({ row: { original: r } }) => grams(r.recoverable_weight) },
    { header: 'Fineness', align: 'right', cell: ({ row: { original: r } }) => Number(r.tested_fineness) },
    { header: 'Fine', align: 'right', cell: ({ row: { original: r } }) => grams(r.fine_weight) },
    { header: 'Output fine', align: 'right', cell: ({ row: { original: r } }) => r.output_fine_weight ? grams(r.output_fine_weight) : '—' },
    ...(can('products.view_cost') ? [{ header: 'Cost', align: 'right', cell: ({ row: { original: r } }) => money(r.cost_amount) } as Col<Batch>] : []),
    { header: 'Status', cell: ({ row: { original: r } }) => <StatusBadge status={r.status} /> },
    { header: '', id: 'a', cell: ({ row: { original: r } }) => can('inventory.old_metal') && next[r.status] ? <Button size="xs" variant="outline" onClick={() => setBatch(r)}>Move</Button> : null },
  ];

  return (
    <div className="p-4 lg:p-6">
      <PageHeader title="Old Gold / Silver Exchange" subtitle="Old metal bought from customers is kept separate from saleable stock."
        actions={can('exchange.create') && <Button onClick={() => setCreating(true)} icon={<Plus className="size-4" />}>New exchange / purchase</Button>} />
      <Tabs value={tab} onValueChange={setTab} tabs={[{ value: 'exchanges', label: 'Exchanges' }, { value: 'batches', label: 'Old metal stock' }]} />
      {tab === 'exchanges' ? (
        <DataTable<Ex> endpoint="/exchanges" columns={cols} params={{ status, from, to }} toolbar={<>
          <Select className="w-44" value={status} onChange={(e) => setStatus(e.target.value)} placeholder="All statuses">{['pending_approval', 'approved', 'settled', 'rejected'].map((s) => <option key={s} value={s}>{label(s)}</option>)}</Select>
          <Input type="date" className="w-36" value={from} onChange={(e) => setFrom(e.target.value)} /><Input type="date" className="w-36" value={to} onChange={(e) => setTo(e.target.value)} />
        </>} />
      ) : (
        <DataTable<Batch> endpoint="/old-metal" columns={bcols} />
      )}
      <NewExchange open={creating} onClose={() => setCreating(false)} onDone={() => qc.invalidateQueries({ queryKey: ['table'] })} />
      <SettleDialog ex={settle} onClose={() => setSettle(null)} />
      <BatchDialog b={batch} onClose={() => setBatch(null)} />
    </div>
  );
}

function NewExchange({ open, onClose, onDone }: { open: boolean; onClose: () => void; onDone: () => void }) {
  const [customer, setCustomer] = useState<Customer | null>(null);
  const [items, setItems] = useState<ExItem[]>([blankEx()]);
  const [mode, setMode] = useState('exchange');
  const [proof, setProof] = useState({ id_proof_type: '', id_proof_number: '' });
  const [remarks, setRemarks] = useState('');
  const payload = exPayload(items);
  const dp = useDebounced(JSON.stringify(payload), 250);
  const key = useMemo(() => newIdemKey(), [open]); // eslint-disable-line react-hooks/exhaustive-deps
  const pv = useQuery({ queryKey: ['ex-pv', dp], queryFn: () => post<{ data: { items: Record<string, string>[]; credit_amount: string } }>('/exchanges/preview', { items: JSON.parse(dp) }).then((r) => r.data), enabled: open && payload.length > 0, retry: false });
  const m = useMutation({
    mutationFn: () => post<{ message: string }>('/exchanges', { customer_id: customer?.id, items: payload, mode, remarks, reason: remarks, ...proof }, key),
    onSuccess: (r) => { toast.success(r.message); onDone(); onClose(); setItems([blankEx()]); setCustomer(null); },
    onError: (e) => toast.error(errMsg(e)),
  });
  return (
    <Dialog open={open} onOpenChange={(o) => !o && onClose()} size="xl" title="New old metal exchange / purchase"
      description="Values use today's buying rate on fine-metal basis. High values or changed rates go to a manager for approval."
      footer={<><span className="mr-auto num text-lg font-semibold text-emerald-800">Credit {money(pv.data?.credit_amount ?? '0')}</span><Button variant="ghost" onClick={onClose}>Cancel</Button><Button disabled={!customer || !payload.length || !!pv.error} loading={m.isPending} onClick={() => m.mutate()}>Save</Button></>}>
      <div className="grid gap-3 sm:grid-cols-4">
        <Field label="Customer" required className="sm:col-span-2"><CustomerPicker value={customer} onChange={setCustomer} /></Field>
        <Field label="Type"><Select value={mode} onChange={(e) => setMode(e.target.value)}><option value="exchange">Exchange (credit for future bill)</option><option value="purchase">Purchase (pay out)</option></Select></Field>
        <Field label="ID proof"><div className="flex gap-1"><Select className="w-24" value={proof.id_proof_type} onChange={(e) => setProof({ ...proof, id_proof_type: e.target.value })} placeholder="Type"><option>Aadhaar</option><option>PAN</option><option>Voter ID</option><option>DL</option></Select><Input value={proof.id_proof_number} onChange={(e) => setProof({ ...proof, id_proof_number: e.target.value })} placeholder="Number" /></div></Field>
      </div>
      <div className="mt-3"><ExchangeEditor items={items} onChange={setItems} preview={pv.data?.items} /></div>
      {pv.error && <div className="mt-2 text-sm text-red-600">{errMsg(pv.error)}</div>}
      <Field label="Remarks / reason" className="mt-3"><Textarea value={remarks} onChange={(e) => setRemarks(e.target.value)} placeholder="Testing notes, reason for higher value…" /></Field>
    </Dialog>
  );
}

function SettleDialog({ ex, onClose }: { ex: Ex | null; onClose: () => void }) {
  const can = useCan();
  const qc = useQueryClient();
  const [method, setMethod] = useState<'advance' | 'payout'>('advance');
  const key = useMemo(() => newIdemKey(), [ex]);
  const m = useMutation({ mutationFn: () => post<{ message: string }>(`/exchanges/${ex!.id}/settle`, { method }, key), onSuccess: (r) => { toast.success(r.message); qc.invalidateQueries({ queryKey: ['table'] }); onClose(); }, onError: (e) => toast.error(errMsg(e)) });
  return (
    <Dialog open={!!ex} onOpenChange={(o) => !o && onClose()} size="sm" title={`Settle ${ex?.exchange_number}`} description={`Unused credit ${money(ex?.available_credit)}. To use it in a bill, select it in POS.`}
      footer={<><Button variant="ghost" onClick={onClose}>Cancel</Button><Button loading={m.isPending} onClick={() => m.mutate()}>Confirm</Button></>}>
      <div className="space-y-2 text-sm">
        <label className="flex items-center gap-2"><input type="radio" checked={method === 'advance'} onChange={() => setMethod('advance')} />Keep as customer advance</label>
        <label className="flex items-center gap-2"><input type="radio" disabled={!can('exchange.payout')} checked={method === 'payout'} onChange={() => setMethod('payout')} />Pay cash from my register {!can('exchange.payout') && '(no permission)'}</label>
      </div>
    </Dialog>
  );
}

function BatchDialog({ b, onClose }: { b: Batch | null; onClose: () => void }) {
  const qc = useQueryClient();
  const [to, setTo] = useState('');
  const [out, setOut] = useState('');
  const [notes, setNotes] = useState('');
  const m = useMutation({ mutationFn: () => post(`/old-metal/${b!.id}/status`, { status: to, output_fine_weight: out || undefined, notes }), onSuccess: () => { toast.success('Batch updated'); qc.invalidateQueries({ queryKey: ['table'] }); onClose(); setTo(''); setOut(''); }, onError: (e) => toast.error(errMsg(e)) });
  return (
    <Dialog open={!!b} onOpenChange={(o) => !o && onClose()} size="sm" title={`Batch ${b?.batch_number}`} description={`Fine ${grams(b?.fine_weight)} · now ${label(b?.status)}`}
      footer={<><Button variant="ghost" onClick={onClose}>Cancel</Button><Button disabled={!to} loading={m.isPending} onClick={() => m.mutate()}>Update</Button></>}>
      <div className="space-y-3">
        <Field label="Move to"><Select value={to} onChange={(e) => setTo(e.target.value)} placeholder="Select">{(next[b?.status ?? ''] ?? []).map((s) => <option key={s} value={s}>{label(s)}</option>)}</Select></Field>
        {['refined', 'converted'].includes(to) && <Field label="Output fine weight" hint="Recovery after melting/refining"><Input value={out} onChange={(e) => setOut(e.target.value)} /></Field>}
        <Field label="Notes"><Textarea value={notes} onChange={(e) => setNotes(e.target.value)} /></Field>
      </div>
    </Dialog>
  );
}
