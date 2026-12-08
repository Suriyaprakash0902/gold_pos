import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { ArrowLeft, HandCoins, Pencil, Printer } from 'lucide-react';
import { useMemo, useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import { toast } from 'sonner';
import { Button, Card, Dialog, Field, Input, KV, NumInput, PageHeader, Select, Skeleton, StatusBadge, Tabs, Textarea } from '@/components/ui';
import { errMsg, get, newIdemKey, post, put } from '@/lib/api';
import { date, dateTime, grams, label, money, monthStart, today } from '@/lib/format';
import { useCan } from '@/store/session';

type C = Record<string, string> & { id: number; sales: { id: number; invoice_number: string; status: string; invoice_total: string; balance_due: string; finalized_at: string; total_net_weight: string }[];
  exchanges: { id: number; exchange_number: string; status: string; credit_amount: string; total_net_weight: string; created_at: string }[]; stats: { invoices: number; total: string; last_visit: string | null } };
type Ledger = { opening_balance: string; closing_balance: string; total_debit: string; total_credit: string; rows: { id: number; created_at: string; entry_type: string; description: string; debit: string; credit: string; balance_after: string }[] };

export default function CustomerDetail() {
  const { id } = useParams();
  const can = useCan();
  const nav = useNavigate();
  const qc = useQueryClient();
  const [tab, setTab] = useState('history');
  const [from, setFrom] = useState(monthStart());
  const [to, setTo] = useState(today());
  const [edit, setEdit] = useState(false);
  const [adv, setAdv] = useState(false);
  const q = useQuery({ queryKey: ['customer', id], queryFn: () => get<{ data: C }>(`/customers/${id}`).then((r) => r.data) });
  const led = useQuery({ queryKey: ['cledger', id, from, to], queryFn: () => get<{ data: Ledger }>(`/customers/${id}/ledger`, { from, to }).then((r) => r.data), enabled: tab === 'ledger' });
  const c = q.data;
  if (!c) return <div className="p-6"><Skeleton className="h-80" /></div>;
  return (
    <div className="mx-auto max-w-6xl p-4 lg:p-6">
      <PageHeader back={<Link to="/customers" className="mb-1 inline-flex items-center gap-1 text-xs text-slate-500"><ArrowLeft className="size-3" />Customers</Link>} title={c.name} subtitle={`${c.mobile ?? ''} ${c.city ?? ''}`}
        actions={<>
          {can('payments.collect') && <Button variant="outline" onClick={() => setAdv(true)} icon={<HandCoins className="size-4" />}>Receive advance</Button>}
          {can('customers.manage') && <Button variant="outline" onClick={() => setEdit(true)} icon={<Pencil className="size-4" />}>Edit</Button>}
        </>} />
      <div className="mb-4 grid gap-3 sm:grid-cols-4">
        <div className="card p-3"><div className="text-xs text-slate-500">Outstanding</div><div className="num text-lg font-semibold text-amber-700">{money(c.balance)}</div></div>
        <div className="card p-3"><div className="text-xs text-slate-500">Advance / credit notes</div><div className="num text-lg font-semibold text-emerald-700">{money(c.advance_balance)}</div></div>
        <div className="card p-3"><div className="text-xs text-slate-500">Lifetime purchases</div><div className="num text-lg font-semibold">{money(c.stats?.total)}</div><div className="text-xs text-slate-500">{c.stats?.invoices} invoices</div></div>
        <div className="card p-3"><div className="text-xs text-slate-500">Last visit</div><div className="text-lg font-semibold">{date(c.stats?.last_visit)}</div></div>
      </div>
      <Tabs value={tab} onValueChange={setTab} tabs={[{ value: 'history', label: 'Purchases' }, { value: 'exchange', label: 'Old gold' }, { value: 'ledger', label: 'Ledger / statement' }, { value: 'profile', label: 'Profile' }]} />
      {tab === 'history' && <Card bodyClass="p-0"><table className="w-full text-sm"><tbody className="divide-y divide-slate-100">
        {c.sales.map((s) => <tr key={s.id} className="cursor-pointer hover:bg-slate-50" onClick={() => nav(`/sales/${s.id}`)}><td className="px-4 py-2 font-medium">{s.invoice_number}</td><td>{dateTime(s.finalized_at)}</td><td className="num">{grams(s.total_net_weight)}</td><td><StatusBadge status={s.status} /></td><td className="num text-right">{money(s.invoice_total)}</td><td className="num px-4 text-right text-amber-700">{Number(s.balance_due) ? money(s.balance_due) : ''}</td></tr>)}
        {!c.sales.length && <tr><td className="p-6 text-center text-slate-400">No purchases yet</td></tr>}
      </tbody></table></Card>}
      {tab === 'exchange' && <Card bodyClass="p-0"><table className="w-full text-sm"><tbody className="divide-y divide-slate-100">
        {c.exchanges.map((e) => <tr key={e.id}><td className="px-4 py-2 font-medium">{e.exchange_number}</td><td>{dateTime(e.created_at)}</td><td className="num">{grams(e.total_net_weight)}</td><td><StatusBadge status={e.status} /></td><td className="num px-4 text-right">{money(e.credit_amount)}</td></tr>)}
        {!c.exchanges.length && <tr><td className="p-6 text-center text-slate-400">No exchanges</td></tr>}
      </tbody></table></Card>}
      {tab === 'ledger' && (
        <div className="space-y-3">
          <div className="no-print flex flex-wrap gap-2"><Input type="date" className="w-40" value={from} onChange={(e) => setFrom(e.target.value)} /><Input type="date" className="w-40" value={to} onChange={(e) => setTo(e.target.value)} /><Button variant="outline" onClick={() => window.print()} icon={<Printer className="size-4" />}>Print statement</Button></div>
          <Card className="print-area" title={`Statement ${date(from)} – ${date(to)}`} bodyClass="p-0">
            <table className="w-full text-sm">
              <thead className="bg-slate-50 text-xs uppercase text-slate-500"><tr><th className="px-3 py-2 text-left">Date</th><th className="text-left">Particulars</th><th className="text-right">Debit</th><th className="text-right">Credit</th><th className="px-3 text-right">Balance</th></tr></thead>
              <tbody className="divide-y divide-slate-100">
                <tr className="bg-slate-50/50"><td className="px-3 py-1.5" colSpan={4}>Opening balance</td><td className="num px-3 text-right">{money(led.data?.opening_balance)}</td></tr>
                {led.data?.rows.map((r) => <tr key={r.id}><td className="px-3 py-1.5 text-xs">{dateTime(r.created_at)}</td><td>{r.description}<span className="text-xs text-slate-400"> · {label(r.entry_type)}</span></td><td className="num text-right">{Number(r.debit) ? money(r.debit) : ''}</td><td className="num text-right">{Number(r.credit) ? money(r.credit) : ''}</td><td className="num px-3 text-right">{money(r.balance_after)}</td></tr>)}
                <tr className="font-semibold"><td className="px-3 py-2" colSpan={2}>Closing balance</td><td className="num text-right">{money(led.data?.total_debit)}</td><td className="num text-right">{money(led.data?.total_credit)}</td><td className="num px-3 text-right">{money(led.data?.closing_balance)}</td></tr>
              </tbody>
            </table>
          </Card>
        </div>
      )}
      {tab === 'profile' && <Card><KV items={[['Email', c.email ?? '—'], ['GSTIN', c.gstin ?? '—'], ['PAN', c.pan ?? '—'], ['ID proof', c.id_proof_type ? `${c.id_proof_type} ${c.id_proof_number}` : '—'], ['Address', c.address ?? '—'], ['State code', c.state_code ?? '—'], ['Type', c.customer_type], ['Credit limit', money(c.credit_limit)], ['Notes', c.notes ?? '—']]} /></Card>}
      <EditDialog open={edit} c={c} onClose={() => setEdit(false)} onDone={() => qc.invalidateQueries({ queryKey: ['customer', id] })} />
      <AdvanceDialog open={adv} c={c} onClose={() => setAdv(false)} onDone={() => qc.invalidateQueries({ queryKey: ['customer', id] })} />
    </div>
  );
}

function EditDialog({ open, c, onClose, onDone }: { open: boolean; c: C; onClose: () => void; onDone: () => void }) {
  const [f, setF] = useState<Record<string, string>>({});
  const v = (k: string) => f[k] ?? c[k] ?? '';
  const m = useMutation({ mutationFn: () => put(`/customers/${c.id}`, Object.fromEntries(['name', 'mobile', 'email', 'address', 'city', 'state_code', 'gstin', 'pan', 'id_proof_type', 'id_proof_number', 'customer_type', 'credit_limit', 'notes'].map((k) => [k, v(k) || null]))),
    onSuccess: () => { toast.success('Saved'); onDone(); onClose(); setF({}); }, onError: (e) => toast.error(errMsg(e)) });
  const F = (k: string, l: string, cls = '') => <Field label={l} className={cls}><Input value={v(k)} onChange={(e) => setF({ ...f, [k]: e.target.value })} /></Field>;
  return (
    <Dialog open={open} onOpenChange={(o) => !o && onClose()} size="lg" title="Edit customer" footer={<Button loading={m.isPending} onClick={() => m.mutate()}>Save</Button>}>
      <div className="grid gap-3 sm:grid-cols-3">
        {F('name', 'Name', 'sm:col-span-2')}{F('mobile', 'Mobile')}{F('email', 'Email')}{F('city', 'City')}{F('state_code', 'State code (e.g. 33)')}{F('gstin', 'GSTIN')}{F('pan', 'PAN')}
        <Field label="Type"><Select value={v('customer_type')} onChange={(e) => setF({ ...f, customer_type: e.target.value })}><option value="retail">Retail</option><option value="wholesale">Wholesale</option><option value="business">Business</option></Select></Field>
        {F('id_proof_type', 'ID proof type')}{F('id_proof_number', 'ID proof number')}
        <Field label="Credit limit"><NumInput value={v('credit_limit')} onChange={(e) => setF({ ...f, credit_limit: e.target.value })} /></Field>
        <Field label="Address" className="sm:col-span-3"><Textarea value={v('address')} onChange={(e) => setF({ ...f, address: e.target.value })} /></Field>
        <Field label="Notes" className="sm:col-span-3"><Textarea value={v('notes')} onChange={(e) => setF({ ...f, notes: e.target.value })} /></Field>
      </div>
    </Dialog>
  );
}

function AdvanceDialog({ open, c, onClose, onDone }: { open: boolean; c: C; onClose: () => void; onDone: () => void }) {
  const [f, setF] = useState({ method: 'cash', amount: '', reference_no: '', notes: '' });
  const key = useMemo(() => newIdemKey(), [open]); // eslint-disable-line react-hooks/exhaustive-deps
  const m = useMutation({ mutationFn: () => post<{ message: string }>(`/customers/${c.id}/advance`, { ...f, reference_no: f.reference_no || undefined }, key),
    onSuccess: (r) => { toast.success(r.message); onDone(); onClose(); setF({ method: 'cash', amount: '', reference_no: '', notes: '' }); }, onError: (e) => toast.error(errMsg(e)) });
  return (
    <Dialog open={open} onOpenChange={(o) => !o && onClose()} size="sm" title={`Advance from ${c.name}`} description="Kept as customer credit and adjustable in any future bill."
      footer={<Button disabled={!(Number(f.amount) > 0)} loading={m.isPending} onClick={() => m.mutate()}>Receive</Button>}>
      <div className="grid gap-3">
        <Field label="Method"><Select value={f.method} onChange={(e) => setF({ ...f, method: e.target.value })}><option value="cash">Cash</option><option value="upi">UPI</option><option value="card">Card</option><option value="bank">Bank</option><option value="cheque">Cheque</option></Select></Field>
        <Field label="Amount" required><NumInput value={f.amount} onChange={(e) => setF({ ...f, amount: e.target.value })} /></Field>
        {f.method !== 'cash' && <Field label="Reference no." required><Input value={f.reference_no} onChange={(e) => setF({ ...f, reference_no: e.target.value })} /></Field>}
        <Field label="Notes"><Input value={f.notes} onChange={(e) => setF({ ...f, notes: e.target.value })} /></Field>
      </div>
    </Dialog>
  );
}
