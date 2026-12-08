import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { HandCoins, Plus } from 'lucide-react';
import { useMemo, useState } from 'react';
import { toast } from 'sonner';
import { DataTable, type Col } from '@/components/DataTable';
import { useDebounced } from '@/components/SearchSelect';
import { Button, Dialog, Field, Input, NumInput, PageHeader, Select, Tabs, Textarea, Toggle } from '@/components/ui';
import { ApiError, errMsg, get, newIdemKey, post, put } from '@/lib/api';
import { date, dateTime, label, money, monthStart, today } from '@/lib/format';
import { useCan } from '@/store/session';

type S = { id: number; name: string; contact_person: string | null; mobile: string | null; email: string | null; gstin: string | null; pan: string | null; state_code: string | null; address: string | null; balance: string; is_active: boolean; notes: string | null };

export default function Suppliers() {
  const can = useCan();
  const [q, setQ] = useState('');
  const dq = useDebounced(q);
  const [due, setDue] = useState(false);
  const [edit, setEdit] = useState<Partial<S> | null>(null);
  const [view, setView] = useState<S | null>(null);
  const cols: Col<S>[] = [
    { header: 'Supplier', sortKey: 'name', cell: ({ row: { original: r } }) => <div className="font-medium">{r.name}<div className="text-xs text-slate-500">{r.contact_person}</div></div> },
    { header: 'Mobile', cell: ({ row: { original: r } }) => r.mobile },
    { header: 'GSTIN', cell: ({ row: { original: r } }) => <span className="text-xs">{r.gstin}</span> },
    { header: 'Payable', align: 'right', sortKey: 'balance', cell: ({ row: { original: r } }) => Number(r.balance) ? <span className={Number(r.balance) > 0 ? 'font-medium text-amber-700' : 'text-emerald-700'}>{money(r.balance)}</span> : '—' },
  ];
  return (
    <div className="p-4 lg:p-6">
      <PageHeader title="Suppliers" actions={can('suppliers.manage') && <Button onClick={() => setEdit({ is_active: true })} icon={<Plus className="size-4" />}>New supplier</Button>} />
      <DataTable<S> endpoint="/suppliers" columns={cols} defaultSort="name" params={{ q: dq, outstanding: due ? 1 : undefined }} onRowClick={setView}
        toolbar={<><Input className="w-64" placeholder="Name / mobile / GSTIN" value={q} onChange={(e) => setQ(e.target.value)} /><Toggle checked={due} onChange={setDue} label="Payable only" /></>} />
      <SupplierForm s={edit} onClose={() => setEdit(null)} />
      <SupplierView s={view} onClose={() => setView(null)} onEdit={(s) => { setView(null); setEdit(s); }} />
    </div>
  );
}

function SupplierForm({ s, onClose }: { s: Partial<S> | null; onClose: () => void }) {
  const qc = useQueryClient();
  const [f, setF] = useState<Partial<S> & { opening_balance?: string }>({});
  const [errs, setErrs] = useState<Record<string, string[]>>({});
  const v = (k: keyof S | 'opening_balance') => ((f as Record<string, unknown>)[k] ?? (s as Record<string, unknown> | null)?.[k] ?? '') as string;
  const m = useMutation({
    mutationFn: () => { const body = { ...s, ...f }; delete (body as Record<string, unknown>).balance; return s?.id ? put(`/suppliers/${s.id}`, body) : post('/suppliers', body); },
    onSuccess: () => { toast.success('Saved'); qc.invalidateQueries({ queryKey: ['table'] }); setF({}); onClose(); },
    onError: (e) => { if (e instanceof ApiError) setErrs(e.errors ?? {}); toast.error(errMsg(e)); },
  });
  const F = (k: keyof S, l: string) => <Field label={l} error={errs[k]?.[0]}><Input value={v(k)} onChange={(e) => setF({ ...f, [k]: e.target.value })} /></Field>;
  return (
    <Dialog open={!!s} onOpenChange={(o) => { if (!o) { onClose(); setF({}); setErrs({}); } }} size="lg" title={s?.id ? 'Edit supplier' : 'New supplier'} footer={<Button loading={m.isPending} onClick={() => m.mutate()}>Save</Button>}>
      <div className="grid gap-3 sm:grid-cols-3">
        {F('name', 'Name *')}{F('contact_person', 'Contact person')}{F('mobile', 'Mobile')}{F('email', 'Email')}{F('gstin', 'GSTIN')}{F('pan', 'PAN')}{F('state_code', 'State code')}
        {!s?.id && <Field label="Opening payable ₹"><NumInput value={v('opening_balance')} onChange={(e) => setF({ ...f, opening_balance: e.target.value })} /></Field>}
        <Field label="Address" className="sm:col-span-3"><Textarea value={v('address')} onChange={(e) => setF({ ...f, address: e.target.value })} /></Field>
      </div>
    </Dialog>
  );
}

function SupplierView({ s, onClose, onEdit }: { s: S | null; onClose: () => void; onEdit: (s: S) => void }) {
  const can = useCan();
  const qc = useQueryClient();
  const [tab, setTab] = useState('purchases');
  const [from, setFrom] = useState(monthStart());
  const [to, setTo] = useState(today());
  const [pay, setPay] = useState({ method: 'bank', amount: '', reference_no: '' });
  const key = useMemo(() => newIdemKey(), [s]);
  const d = useQuery({ queryKey: ['supplier', s?.id], queryFn: () => get<{ data: S & { purchases: { id: number; purchase_number: string; supplier_invoice_no: string; status: string; total_amount: string; balance_amount: string; purchase_date: string }[] } }>(`/suppliers/${s!.id}`).then((r) => r.data), enabled: !!s });
  const l = useQuery({ queryKey: ['sledger', s?.id, from, to], queryFn: () => get<{ data: { opening_balance: string; closing_balance: string; rows: { id: number; created_at: string; description: string; debit: string; credit: string; balance_after: string; entry_type: string }[] } }>(`/suppliers/${s!.id}/ledger`, { from, to }).then((r) => r.data), enabled: !!s && tab === 'ledger' });
  const m = useMutation({ mutationFn: () => post<{ message: string }>(`/suppliers/${s!.id}/pay`, pay, key), onSuccess: (r) => { toast.success(r.message); qc.invalidateQueries({ queryKey: ['table'] }); qc.invalidateQueries({ queryKey: ['sledger'] }); setPay({ method: 'bank', amount: '', reference_no: '' }); }, onError: (e) => toast.error(errMsg(e)) });
  return (
    <Dialog open={!!s} onOpenChange={(o) => !o && onClose()} size="xl" title={s?.name ?? ''} description={`Payable ${money(s?.balance)} · ${s?.gstin ?? ''}`}
      footer={can('suppliers.manage') && s && <Button variant="outline" onClick={() => onEdit(s)}>Edit</Button>}>
      <Tabs value={tab} onValueChange={setTab} tabs={[{ value: 'purchases', label: 'Purchases' }, { value: 'ledger', label: 'Ledger' }, ...(can('payments.supplier_pay') ? [{ value: 'pay', label: 'Pay on account' }] : [])]} />
      {tab === 'purchases' && <table className="w-full text-sm"><tbody className="divide-y divide-slate-100">{d.data?.purchases.map((p) => <tr key={p.id}><td className="py-1.5 font-medium">{p.purchase_number ?? `Draft #${p.id}`}</td><td>{p.supplier_invoice_no}</td><td>{date(p.purchase_date)}</td><td>{label(p.status)}</td><td className="num text-right">{money(p.total_amount)}</td><td className="num text-right text-amber-700">{Number(p.balance_amount) ? money(p.balance_amount) : ''}</td></tr>)}</tbody></table>}
      {tab === 'ledger' && <>
        <div className="mb-2 flex gap-2"><Input type="date" className="w-40" value={from} onChange={(e) => setFrom(e.target.value)} /><Input type="date" className="w-40" value={to} onChange={(e) => setTo(e.target.value)} /></div>
        <table className="w-full text-sm"><tbody className="divide-y divide-slate-100">
          <tr><td colSpan={4}>Opening</td><td className="num text-right">{money(l.data?.opening_balance)}</td></tr>
          {l.data?.rows.map((r) => <tr key={r.id}><td className="py-1 text-xs">{dateTime(r.created_at)}</td><td>{r.description}</td><td className="num text-right">{Number(r.debit) ? money(r.debit) : ''}</td><td className="num text-right">{Number(r.credit) ? money(r.credit) : ''}</td><td className="num text-right">{money(r.balance_after)}</td></tr>)}
          <tr className="font-semibold"><td colSpan={4}>Closing</td><td className="num text-right">{money(l.data?.closing_balance)}</td></tr>
        </tbody></table></>}
      {tab === 'pay' && <div className="grid max-w-md gap-3">
        <Field label="Method"><Select value={pay.method} onChange={(e) => setPay({ ...pay, method: e.target.value })}><option value="bank">Bank</option><option value="cash">Cash</option><option value="upi">UPI</option><option value="cheque">Cheque</option></Select></Field>
        <Field label="Amount"><NumInput value={pay.amount} onChange={(e) => setPay({ ...pay, amount: e.target.value })} /></Field>
        {pay.method !== 'cash' && <Field label="Reference"><Input value={pay.reference_no} onChange={(e) => setPay({ ...pay, reference_no: e.target.value })} /></Field>}
        <Button disabled={!(Number(pay.amount) > 0)} loading={m.isPending} onClick={() => m.mutate()} icon={<HandCoins className="size-4" />}>Record payment</Button>
      </div>}
    </Dialog>
  );
}
