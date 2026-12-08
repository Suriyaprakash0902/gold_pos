import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Lock, LockOpen } from 'lucide-react';
import { useMemo, useState } from 'react';
import { toast } from 'sonner';
import { DataTable, type Col } from '@/components/DataTable';
import { Button, Card, Dialog, Field, Input, KV, NumInput, PageHeader, Select, Skeleton, StatusBadge, Tabs, Textarea } from '@/components/ui';
import { errMsg, get, newIdemKey, post } from '@/lib/api';
import { dateTime, label, money } from '@/lib/format';
import { useCan } from '@/store/session';

type Session = { id: number; status: string; opening_cash: string; expected_cash: string; opened_at: string; summary: { by_type: Record<string, { total: string; count: number }>; payments: { method: string; direction: string; total: string }[] } };
type Reg = { registers: { id: number; name: string; session: { id: number; status: string; opened_at: string; opened_by: string } | null }[]; my_session: Session | null };
const DENOMS = [2000, 500, 200, 100, 50, 20, 10, 5, 2, 1];

export default function CashRegister() {
  const can = useCan();
  const qc = useQueryClient();
  const [tab, setTab] = useState('my');
  const q = useQuery({ queryKey: ['registers'], queryFn: () => get<{ data: Reg }>('/cash-registers').then((r) => r.data), refetchInterval: 30_000 });
  const [regId, setRegId] = useState<number | ''>('');
  const [opening, setOpening] = useState('');
  const [closing, setClosing] = useState(false);
  const [move, setMove] = useState<'receipt' | 'payout' | null>(null);
  const refresh = () => qc.invalidateQueries({ queryKey: ['registers'] });
  const open = useMutation({ mutationFn: () => post('/cash-registers/open', { cash_register_id: regId, opening_cash: opening || '0' }), onSuccess: () => { toast.success('Register opened'); refresh(); }, onError: (e) => toast.error(errMsg(e)) });
  const s = q.data?.my_session;
  const free = q.data?.registers.filter((r) => !r.session) ?? [];
  const scols: Col<Record<string, any>>[] = [ // eslint-disable-line @typescript-eslint/no-explicit-any
    { header: 'Register', cell: ({ row: { original: r } }) => r.register?.name }, { header: 'Cashier', cell: ({ row: { original: r } }) => r.opener?.name },
    { header: 'Opened', cell: ({ row: { original: r } }) => <span className="text-xs">{dateTime(r.opened_at)}</span> }, { header: 'Closed', cell: ({ row: { original: r } }) => <span className="text-xs">{dateTime(r.closed_at)}</span> },
    { header: 'Expected', align: 'right', cell: ({ row: { original: r } }) => money(r.expected_cash) }, { header: 'Counted', align: 'right', cell: ({ row: { original: r } }) => money(r.counted_cash) },
    { header: 'Difference', align: 'right', cell: ({ row: { original: r } }) => r.difference === null ? '—' : <span className={Number(r.difference) === 0 ? 'text-emerald-700' : 'font-semibold text-red-600'}>{money(r.difference)}</span> },
    { header: 'Status', cell: ({ row: { original: r } }) => <StatusBadge status={r.status} /> },
  ];
  return (
    <div className="mx-auto max-w-5xl p-4 lg:p-6">
      <PageHeader title="Cash Register" subtitle="Open your counter before taking cash. Closing with a difference goes to a manager for approval." />
      <Tabs value={tab} onValueChange={setTab} tabs={[{ value: 'my', label: 'My register' }, { value: 'history', label: can('cash_register.view_all') ? 'All sessions' : 'My sessions' }]} />
      {tab === 'my' && (q.isLoading ? <Skeleton className="h-60" /> : s ? (
        <div className="grid gap-4 md:grid-cols-2">
          <Card title={<span className="flex items-center gap-2"><LockOpen className="size-4 text-emerald-600" />Open since {dateTime(s.opened_at)}</span>}>
            <div className="text-xs uppercase text-slate-500">Expected cash in drawer</div>
            <div className="num text-3xl font-bold text-emerald-800">{money(s.expected_cash)}</div>
            <div className="mt-4 grid grid-cols-3 gap-2">
              <Button variant="outline" onClick={() => setMove('receipt')}>Cash in</Button>
              <Button variant="outline" onClick={() => setMove('payout')}>Cash out</Button>
              <Button variant="danger" onClick={() => setClosing(true)} icon={<Lock className="size-4" />}>Close</Button>
            </div>
          </Card>
          <Card title="Today's movements">
            <KV cols={2} items={[['Opening', money(s.opening_cash)], ...Object.entries(s.summary.by_type).filter(([k]) => k !== 'opening').map(([k, v]) => [`${label(k)} (${v.count})`, money(v.total)] as [string, string])]} />
            <div className="mt-3 text-xs font-semibold uppercase text-slate-500">All methods (this session)</div>
            {s.summary.payments.map((p, i) => <div key={i} className="flex justify-between text-sm"><span>{label(p.method)} {p.direction === 'out' ? 'out' : 'in'}</span><span className="num">{money(p.total)}</span></div>)}
          </Card>
        </div>
      ) : (
        <Card title="Open a register">
          {free.length ? (
            <div className="flex flex-wrap items-end gap-3">
              <Field label="Counter"><Select className="w-48" value={regId} onChange={(e) => setRegId(Number(e.target.value) || '')} placeholder="Select">{free.map((r) => <option key={r.id} value={r.id}>{r.name}</option>)}</Select></Field>
              <Field label="Opening cash"><NumInput className="w-40" value={opening} onChange={(e) => setOpening(e.target.value)} /></Field>
              <Button disabled={!regId} loading={open.isPending} onClick={() => open.mutate()} icon={<LockOpen className="size-4" />}>Open register</Button>
            </div>
          ) : <p className="text-sm text-slate-500">All counters are in use: {q.data?.registers.map((r) => `${r.name} (${r.session?.opened_by})`).join(', ')}</p>}
        </Card>
      ))}
      {tab === 'history' && <DataTable endpoint="/cash-registers/sessions" columns={scols} />}
      {s && <CloseDialog open={closing} s={s} onClose={() => setClosing(false)} onDone={refresh} />}
      <MoveDialog type={move} onClose={() => setMove(null)} onDone={refresh} />
    </div>
  );
}

function CloseDialog({ open, s, onClose, onDone }: { open: boolean; s: Session; onClose: () => void; onDone: () => void }) {
  const [d, setD] = useState<Record<number, string>>({});
  const [notes, setNotes] = useState('');
  const counted = DENOMS.reduce((sum, v) => sum + v * Number(d[v] || 0), 0);
  const diff = counted - Number(s.expected_cash);
  const m = useMutation({ mutationFn: () => post<{ message: string }>('/cash-registers/close', { counted_cash: counted.toFixed(2), denominations: d, notes }), onSuccess: (r) => { toast.success(r.message); onDone(); onClose(); }, onError: (e) => toast.error(errMsg(e)) });
  return (
    <Dialog open={open} onOpenChange={(o) => !o && onClose()} size="md" title="Close register – count cash"
      footer={<><span className={`mr-auto num font-semibold ${diff === 0 ? 'text-emerald-700' : 'text-red-600'}`}>{diff === 0 ? 'Matches ✓' : `Difference ${money(diff)}`}</span><Button variant="danger" loading={m.isPending} disabled={diff !== 0 && notes.trim().length < 3} onClick={() => m.mutate()}>{diff === 0 ? 'Close register' : 'Close & request approval'}</Button></>}>
      <div className="grid grid-cols-2 gap-2 sm:grid-cols-5">
        {DENOMS.map((v) => <Field key={v} label={`₹${v} ×`}><NumInput className="h-8" value={d[v] ?? ''} onChange={(e) => setD({ ...d, [v]: e.target.value })} /></Field>)}
      </div>
      <KV cols={2} items={[['Counted', money(counted)], ['Expected', money(s.expected_cash)]]} />
      {diff !== 0 && <Field label="Explain the difference" required className="mt-3"><Textarea value={notes} onChange={(e) => setNotes(e.target.value)} /></Field>}
    </Dialog>
  );
}

function MoveDialog({ type, onClose, onDone }: { type: 'receipt' | 'payout' | null; onClose: () => void; onDone: () => void }) {
  const [amount, setAmount] = useState('');
  const [notes, setNotes] = useState('');
  const key = useMemo(() => newIdemKey(), [type]);
  const m = useMutation({ mutationFn: () => post('/cash-registers/movement', { type, amount, notes }, key), onSuccess: () => { toast.success('Recorded'); onDone(); onClose(); setAmount(''); setNotes(''); }, onError: (e) => toast.error(errMsg(e)) });
  return (
    <Dialog open={!!type} onOpenChange={(o) => !o && onClose()} size="sm" title={type === 'receipt' ? 'Cash in (float / from bank)' : 'Cash out (to bank / safe)'}
      footer={<Button disabled={!(Number(amount) > 0) || notes.length < 3} loading={m.isPending} onClick={() => m.mutate()}>Record</Button>}>
      <div className="grid gap-3"><Field label="Amount"><NumInput value={amount} onChange={(e) => setAmount(e.target.value)} /></Field><Field label="Reason" required><Input value={notes} onChange={(e) => setNotes(e.target.value)} /></Field></div>
    </Dialog>
  );
}
