import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { CalendarClock, HandCoins, PiggyBank, Plus, Printer, UserPlus, XCircle } from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { toast } from 'sonner';
import { CustomerPicker, PaymentPanel, type Customer, type Tender } from '@/components/billing';
import { DataTable, type Col } from '@/components/DataTable';
import { useDebounced } from '@/components/SearchSelect';
import { Badge, Button, Card, Dialog, Empty, Field, Input, KV, NumInput, PageHeader, Select, Skeleton, Stat, StatusBadge, Tabs, Textarea, Toggle } from '@/components/ui';
import { errMsg, get, newIdemKey, post, put } from '@/lib/api';
import { cn, grams, money } from '@/lib/format';
import { useMasters } from '@/lib/hooks';
import { useCan } from '@/store/session';

export type Scheme = {
  id: number; code: string; name: string; scheme_type: 'amount' | 'weight'; installment_amount: string; duration_months: number;
  bonus_type: 'none' | 'installments' | 'fixed' | 'percent'; bonus_value: string; purity_id: number | null; purity?: { label: string } | null;
  allow_early_redemption: boolean; description: string | null; terms: string | null; is_active: boolean; active_members?: number;
};
export type Valuation = { eligible: boolean; reason: string | null; full_term: boolean; total_paid: string; weight: string; bonus_weight: string; rate: string | null; bonus: string; value: string };
export type Member = {
  id: number; enrollment_number: string; scheme_type: 'amount' | 'weight'; installment_amount: string; duration_months: number; installments_paid: number;
  bonus_type: string; bonus_value: string; total_paid: string; total_weight: string; start_date: string; maturity_date: string; status: string;
  allow_early_redemption: boolean; nominee: string | null; notes: string | null; redeemed_value: string; redeemed_at: string | null; refund_amount: string; closure_charge: string; close_reason: string | null;
  customer: { id: number; name: string; mobile: string | null } | null; scheme?: { id: number; code: string; name: string }; purity?: { label: string } | null;
  due_installments: number; due_amount: string; next_due_date: string | null; valuation: Valuation;
};
type Installment = { id: number; installment_no: number; amount: string; rate_per_gram: string | null; weight: string; receipt_number: string; status: string; paid_at: string; creator?: { name: string } };
type Summary = { active: number; matured: number; deposits: string; collected_this_month: string; maturing_30d: number };

export const bonusText = (s: { scheme_type: string; bonus_type: string; bonus_value: string }) => {
  const v = Number(s.bonus_value);
  if (s.bonus_type === 'none' || !v) return 'No bonus';
  const unit = s.scheme_type === 'weight' ? 'g' : '';
  if (s.bonus_type === 'installments') return `${v} instalment${v === 1 ? '' : 's'} free`;
  if (s.bonus_type === 'percent') return `${v}% bonus`;
  return s.scheme_type === 'weight' ? `${v}${unit} bonus` : `${money(v)} bonus`;
};
const date = (d?: string | null) => (d ? new Date(d).toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' }) : '—');

export default function Chits() {
  const can = useCan();
  const [tab, setTab] = useState('members');
  const [enroll, setEnroll] = useState(false);
  const [open, setOpen] = useState<number | null>(null);
  const summary = useQuery({ queryKey: ['chit-summary'], queryFn: () => get<{ data: Summary }>('/chits/summary').then((r) => r.data) });
  const s = summary.data;
  return (
    <div className="p-4 lg:p-6">
      <PageHeader title="Chit / Savings Schemes" subtitle="Monthly jewellery savings plans – enrol customers, collect instalments, redeem at POS on maturity."
        actions={can('chit.enroll') && <Button onClick={() => setEnroll(true)} icon={<UserPlus className="size-4" />}>Enrol customer</Button>} />
      <div className="mb-4 grid grid-cols-2 gap-3 md:grid-cols-5">
        <Stat tone="emerald" label="Active members" value={s?.active ?? '—'} icon={<PiggyBank className="size-4" />} />
        <Stat tone="gold" label="Matured – ready to redeem" value={s?.matured ?? '—'} />
        <Stat label="Deposits held" value={s ? money(s.deposits) : '—'} hint="Liability until redeemed" />
        <Stat label="Collected this month" value={s ? money(s.collected_this_month) : '—'} />
        <Stat label="Maturing in 30 days" value={s?.maturing_30d ?? '—'} icon={<CalendarClock className="size-4" />} />
      </div>
      <Tabs value={tab} onValueChange={setTab} tabs={[{ value: 'members', label: 'Members' }, { value: 'schemes', label: 'Scheme plans' }]} />
      {tab === 'members' ? <Members onOpen={setOpen} /> : <Schemes />}
      <EnrollDialog open={enroll} onClose={() => setEnroll(false)} onDone={(id) => { setEnroll(false); setOpen(id); }} />
      <MemberDialog id={open} onClose={() => setOpen(null)} />
    </div>
  );
}

// ------------------------------------------------------------------ members list
function Members({ onOpen }: { onOpen: (id: number) => void }) {
  const [q, setQ] = useState('');
  const dq = useDebounced(q);
  const [status, setStatus] = useState('active,matured');
  const cols: Col<Member>[] = [
    { header: 'Membership', cell: ({ row: { original: r } }) => <div><div className="font-medium">{r.enrollment_number}</div><div className="text-xs text-slate-500">{r.scheme?.name}</div></div> },
    { header: 'Customer', cell: ({ row: { original: r } }) => <div><div className="font-medium">{r.customer?.name}</div><div className="num text-xs text-slate-500">{r.customer?.mobile}</div></div> },
    { header: 'Progress', cell: ({ row: { original: r } }) => <Progress paid={r.installments_paid} total={r.duration_months} /> },
    { header: 'Paid', align: 'right', sortKey: 'total_paid', cell: ({ row: { original: r } }) => <div className="num"><div>{money(r.total_paid)}</div>{r.scheme_type === 'weight' && <div className="text-xs text-gold-700">{grams(r.total_weight)} {r.purity?.label}</div>}</div> },
    { header: 'Next due', cell: ({ row: { original: r } }) => r.status !== 'active' ? '—' : r.due_installments > 0
      ? <Badge tone="red">{r.due_installments} overdue · {money(r.due_amount)}</Badge> : <span className="text-xs text-slate-600">{date(r.next_due_date)}</span> },
    { header: 'Maturity', sortKey: 'maturity_date', cell: ({ row: { original: r } }) => <span className="text-xs">{date(r.maturity_date)}</span> },
    { header: 'Value now', align: 'right', cell: ({ row: { original: r } }) => r.valuation.eligible ? <span className="num font-medium text-emerald-700">{money(r.valuation.value)}</span> : <span className="text-xs text-slate-400">—</span> },
    { header: 'Status', cell: ({ row: { original: r } }) => <StatusBadge status={r.status} /> },
  ];
  return (
    <DataTable<Member> endpoint="/chits" columns={cols} queryKey={['chits']} params={{ q: dq, status: status || undefined }} onRowClick={(r) => onOpen(r.id)}
      empty={<Empty icon={<PiggyBank className="size-6" />} title="No chit members" hint="Use “Enrol customer” to start a savings plan." />}
      toolbar={<>
        <Input className="w-64" placeholder="Membership no / customer / mobile" value={q} onChange={(e) => setQ(e.target.value)} />
        <Select className="w-48" value={status} onChange={(e) => setStatus(e.target.value)}>
          <option value="active,matured">Running (active + matured)</option><option value="active">Active</option><option value="matured">Matured</option>
          <option value="redeemed">Redeemed</option><option value="closed,cancelled">Closed / cancelled</option><option value="">All</option>
        </Select>
      </>} />
  );
}

function Progress({ paid, total }: { paid: number; total: number }) {
  const pct = Math.min(100, Math.round((paid / Math.max(total, 1)) * 100));
  return (
    <div className="w-32">
      <div className="mb-0.5 flex justify-between text-xs"><span className="num font-medium">{paid}/{total}</span><span className="text-slate-400">{pct}%</span></div>
      <div className="h-1.5 rounded-full bg-slate-100"><div className="h-1.5 rounded-full bg-emerald-600" style={{ width: `${pct}%` }} /></div>
    </div>
  );
}

// ------------------------------------------------------------------ member detail / passbook
function MemberDialog({ id, onClose }: { id: number | null; onClose: () => void }) {
  const can = useCan();
  const [collect, setCollect] = useState(false);
  const [closing, setClosing] = useState(false);
  const d = useQuery({ queryKey: ['chit', id], queryFn: () => get<{ data: Member & { installments: Installment[]; sale?: { id: number; invoice_number: string } | null } }>(`/chits/${id}`).then((r) => r.data), enabled: !!id });
  const m = d.data;
  const v = m?.valuation;
  return (
    <Dialog open={!!id} onOpenChange={(o) => !o && onClose()} size="xl"
      title={m ? <span className="flex items-center gap-2">{m.enrollment_number}<StatusBadge status={m.status} /></span> : 'Membership'}
      description={m ? `${m.customer?.name ?? ''} · ${m.scheme?.name ?? ''}` : undefined}
      footer={m && <>
        <Button variant="ghost" onClick={() => window.print()} icon={<Printer className="size-4" />}>Print passbook</Button>
        {['active', 'matured'].includes(m.status) && can('chit.close') && <Button variant="outline" className="text-red-600" onClick={() => setClosing(true)} icon={<XCircle className="size-4" />}>Close & refund</Button>}
        {m.status === 'active' && can('chit.collect') && <Button onClick={() => setCollect(true)} icon={<HandCoins className="size-4" />}>Collect instalment</Button>}
      </>}>
      {!m ? <Skeleton className="h-64" /> : (
        <div className="print-area space-y-4">
          <div className="grid gap-3 md:grid-cols-3">
            <Card title="Plan" className="md:col-span-2">
              <KV cols={3} items={[
                ['Instalment', <b key="i">{money(m.installment_amount)} / month</b>],
                ['Duration', `${m.duration_months} months`],
                ['Type', m.scheme_type === 'weight' ? `Gold weight (${m.purity?.label ?? ''})` : 'Fixed amount'],
                ['Bonus', bonusText(m)],
                ['Started', date(m.start_date)],
                ['Matures', date(m.maturity_date)],
                ['Customer', <span key="c">{m.customer?.name} <span className="num text-xs text-slate-500">{m.customer?.mobile}</span></span>],
                ['Nominee', m.nominee ?? '—'],
                ['Early redemption', m.allow_early_redemption ? 'Allowed (no bonus)' : 'Only on maturity'],
              ]} />
              <div className="mt-3"><Progress paid={m.installments_paid} total={m.duration_months} /></div>
              {m.status === 'active' && m.due_installments > 0 && <div className="mt-2 rounded-md bg-red-50 px-3 py-1.5 text-sm text-red-700">{m.due_installments} instalment(s) overdue – {money(m.due_amount)}</div>}
            </Card>
            <Card title="Value">
              <div className="space-y-1 text-sm">
                <Row l="Total paid" v={money(m.total_paid)} />
                {m.scheme_type === 'weight' && <Row l="Gold saved" v={`${grams(m.total_weight)}${Number(v?.bonus_weight) > 0 ? ` + ${grams(v?.bonus_weight)} bonus` : ''}`} />}
                {m.scheme_type === 'weight' && v?.rate && <Row l="Today's rate" v={`${money(v.rate)}/g`} />}
                {m.status === 'redeemed' ? <>
                  <Row l="Redeemed for" v={money(m.redeemed_value)} strong />
                  <div className="text-xs text-slate-500">on {date(m.redeemed_at)}{m.sale ? ` · invoice ${m.sale.invoice_number}` : ''}</div>
                </> : ['closed', 'cancelled'].includes(m.status) ? <>
                  <Row l="Refunded" v={money(m.refund_amount)} strong />
                  {Number(m.closure_charge) > 0 && <Row l="Closure charge" v={money(m.closure_charge)} />}
                  <div className="text-xs text-slate-500">{m.close_reason}</div>
                </> : <>
                  <Row l={Number(v?.bonus) >= 0 ? 'Bonus' : 'Rate difference'} v={money(v?.bonus)} />
                  <div className="my-1 border-t border-dashed border-slate-200" />
                  <Row l="Redeemable value" v={money(v?.value)} strong />
                  {v?.eligible ? <div className="mt-1 rounded bg-emerald-50 px-2 py-1 text-xs text-emerald-800">Ready – select this chit in POS to redeem.</div>
                    : <div className="mt-1 rounded bg-amber-50 px-2 py-1 text-xs text-amber-800">{v?.reason}</div>}
                </>}
              </div>
            </Card>
          </div>
          <Card title="Passbook" bodyClass="p-0">
            {m.installments.length ? (
              <table className="w-full text-sm">
                <thead className="bg-slate-50 text-xs uppercase text-slate-500"><tr><th className="px-3 py-2 text-left">#</th><th className="text-left">Date</th><th className="text-left">Receipt</th><th className="text-right">Amount</th>{m.scheme_type === 'weight' && <><th className="text-right">Rate / g</th><th className="text-right">Gold</th></>}<th className="px-3 text-left">By</th></tr></thead>
                <tbody className="divide-y divide-slate-100">
                  {m.installments.map((i) => (
                    <tr key={i.id} className={cn(i.status === 'reversed' && 'text-slate-400 line-through')}>
                      <td className="px-3 py-1.5 num">{i.installment_no}</td><td>{date(i.paid_at)}</td><td className="text-xs">{i.receipt_number}</td>
                      <td className="num text-right">{money(i.amount)}</td>
                      {m.scheme_type === 'weight' && <><td className="num text-right">{i.rate_per_gram ? money(i.rate_per_gram) : '—'}</td><td className="num text-right">{grams(i.weight)}</td></>}
                      <td className="px-3 text-xs text-slate-500">{i.creator?.name}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            ) : <Empty title="No instalments yet" />}
          </Card>
        </div>
      )}
      {m && <CollectDialog open={collect} member={m} onClose={() => setCollect(false)} />}
      {m && <CloseDialog open={closing} member={m} onClose={() => setClosing(false)} />}
    </Dialog>
  );
}

const Row = ({ l, v, strong }: { l: string; v: string; strong?: boolean }) => (
  <div className={cn('flex justify-between', strong && 'text-base font-semibold text-emerald-800')}><span className={strong ? '' : 'text-slate-500'}>{l}</span><span className="num">{v}</span></div>
);

function useInvalidateChits() {
  const qc = useQueryClient();
  return () => { qc.invalidateQueries({ queryKey: ['chits'] }); qc.invalidateQueries({ queryKey: ['chit'] }); qc.invalidateQueries({ queryKey: ['chit-summary'] }); qc.invalidateQueries({ queryKey: ['pos-chits'] }); };
}

function CollectDialog({ open, member, onClose }: { open: boolean; member: Member; onClose: () => void }) {
  const left = member.duration_months - member.installments_paid;
  const [months, setMonths] = useState('1');
  const [tenders, setTenders] = useState<Tender[]>([]);
  const key = useRef(newIdemKey());
  const inv = useInvalidateChits();
  const due = (Number(member.installment_amount) * (Number(months) || 0)).toFixed(2);
  useEffect(() => { if (open) { setMonths(String(Math.max(1, Math.min(left, member.due_installments || 1)))); setTenders([]); key.current = newIdemKey(); } }, [open, left, member.due_installments]);
  useEffect(() => { if (tenders.length === 1 && tenders[0].method === 'cash') setTenders([{ ...tenders[0], amount: due }]); // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [due]);
  const paid = tenders.reduce((s, t) => s + Number(t.amount || 0), 0);
  const m = useMutation({
    mutationFn: () => post<{ message: string }>(`/chits/${member.id}/collect`, { months: Number(months), payments: tenders.filter((t) => Number(t.amount) > 0).map(({ method, amount, reference_no }) => ({ method, amount, reference_no: reference_no || undefined })) }, key.current),
    onSuccess: (r) => { toast.success(r.message); inv(); onClose(); },
    onError: (e) => toast.error(errMsg(e)),
  });
  return (
    <Dialog open={open} onOpenChange={(o) => !o && onClose()} size="sm" title={`Collect instalment – ${member.enrollment_number}`}
      footer={<Button loading={m.isPending} disabled={Math.abs(paid - Number(due)) > 0.001 || !Number(months)} onClick={() => m.mutate()}>Receive {money(due)}</Button>}>
      <div className="space-y-3">
        <Field label="Number of instalments" hint={`${left} remaining · ${money(member.installment_amount)} each`}>
          <NumInput value={months} onChange={(e) => setMonths(String(Math.min(left, Math.max(0, Math.floor(Number(e.target.value) || 0)))))} />
        </Field>
        {member.scheme_type === 'weight' && <div className="rounded bg-gold-50 px-3 py-2 text-xs text-gold-700">Gold is credited at today's {member.purity?.label} selling rate.</div>}
        <PaymentPanel due={due} tenders={tenders} onChange={setTenders} />
      </div>
    </Dialog>
  );
}

function CloseDialog({ open, member, onClose }: { open: boolean; member: Member; onClose: () => void }) {
  const [f, setF] = useState({ reason: '', closure_charge: '0', method: 'cash', reference_no: '' });
  const inv = useInvalidateChits();
  const refund = Math.max(0, Number(member.total_paid) - Number(f.closure_charge || 0)).toFixed(2);
  const m = useMutation({
    mutationFn: () => post<{ message: string }>(`/chits/${member.id}/close`, { ...f, reference_no: f.reference_no || undefined }),
    onSuccess: (r) => { toast.success(r.message); inv(); onClose(); },
    onError: (e) => toast.error(errMsg(e)),
  });
  return (
    <Dialog open={open} onOpenChange={(o) => !o && onClose()} size="sm" title="Close membership & refund"
      description="The customer gets back what they paid, minus any closure charge. Bonus is not paid on early closure."
      footer={<Button variant="danger" loading={m.isPending} disabled={f.reason.length < 3} onClick={() => m.mutate()}>Close & refund {money(refund)}</Button>}>
      <div className="space-y-3">
        <Field label="Reason" required><Textarea value={f.reason} onChange={(e) => setF({ ...f, reason: e.target.value })} /></Field>
        <div className="grid grid-cols-2 gap-2">
          <Field label="Closure charge ₹" hint={`Paid ${money(member.total_paid)}`}><NumInput value={f.closure_charge} onChange={(e) => setF({ ...f, closure_charge: e.target.value })} /></Field>
          <Field label="Refund by"><Select value={f.method} onChange={(e) => setF({ ...f, method: e.target.value })}><option value="cash">Cash</option><option value="upi">UPI</option><option value="bank">Bank</option><option value="cheque">Cheque</option></Select></Field>
        </div>
        {f.method !== 'cash' && <Field label="Reference no." required><Input value={f.reference_no} onChange={(e) => setF({ ...f, reference_no: e.target.value })} /></Field>}
      </div>
    </Dialog>
  );
}

// ------------------------------------------------------------------ enrolment
function EnrollDialog({ open, onClose, onDone }: { open: boolean; onClose: () => void; onDone: (id: number) => void }) {
  const can = useCan();
  const schemes = useQuery({ queryKey: ['chit-schemes', 'active'], queryFn: () => get<{ data: Scheme[] }>('/chit-schemes', { active: 1 }).then((r) => r.data), enabled: open });
  const [customer, setCustomer] = useState<Customer | null>(null);
  const [schemeId, setSchemeId] = useState('');
  const [start, setStart] = useState(new Date().toISOString().slice(0, 10));
  const [nominee, setNominee] = useState('');
  const [payNow, setPayNow] = useState(true);
  const [tenders, setTenders] = useState<Tender[]>([]);
  const key = useRef(newIdemKey());
  const inv = useInvalidateChits();
  const scheme = schemes.data?.find((s) => String(s.id) === schemeId);
  useEffect(() => { if (open) { setCustomer(null); setSchemeId(''); setNominee(''); setTenders([]); setPayNow(can('chit.collect')); key.current = newIdemKey(); } // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [open]);
  const first = scheme?.installment_amount ?? '0';
  const paid = tenders.reduce((s, t) => s + Number(t.amount || 0), 0);
  const payOk = !payNow || Math.abs(paid - Number(first)) < 0.001;
  const m = useMutation({
    mutationFn: () => post<{ data: Member; message: string }>('/chits', {
      chit_scheme_id: Number(schemeId), customer_id: customer?.id, start_date: start, nominee: nominee || undefined,
      payments: payNow ? tenders.filter((t) => Number(t.amount) > 0).map(({ method, amount, reference_no }) => ({ method, amount, reference_no: reference_no || undefined })) : undefined,
    }, key.current),
    onSuccess: (r) => { toast.success(r.message); inv(); onDone(r.data.id); },
    onError: (e) => toast.error(errMsg(e)),
  });
  return (
    <Dialog open={open} onOpenChange={(o) => !o && onClose()} size="lg" title="Enrol customer in a chit scheme"
      footer={<Button loading={m.isPending} disabled={!customer || !scheme || !payOk} onClick={() => m.mutate()} icon={<UserPlus className="size-4" />}>Enrol{payNow && scheme ? ` & receive ${money(first)}` : ''}</Button>}>
      <div className="grid gap-4 md:grid-cols-2">
        <div className="space-y-3">
          <Field label="Customer" required><CustomerPicker value={customer} onChange={setCustomer} /></Field>
          <Field label="Scheme" required>
            <Select value={schemeId} onChange={(e) => setSchemeId(e.target.value)} placeholder={schemes.data?.length === 0 ? 'No active schemes – create one first' : 'Select scheme'}>
              {schemes.data?.map((s) => <option key={s.id} value={s.id}>{s.name} · {money(s.installment_amount)} × {s.duration_months}</option>)}
            </Select>
          </Field>
          <div className="grid grid-cols-2 gap-2">
            <Field label="Start date"><Input type="date" value={start} onChange={(e) => setStart(e.target.value)} /></Field>
            <Field label="Nominee"><Input value={nominee} onChange={(e) => setNominee(e.target.value)} /></Field>
          </div>
          {scheme && <SchemeSummary s={scheme} />}
        </div>
        <div className="space-y-3">
          {can('chit.collect') && <Toggle checked={payNow} onChange={setPayNow} label="Collect the first instalment now" />}
          {payNow && scheme && <PaymentPanel due={first} tenders={tenders} onChange={setTenders} />}
          {payNow && !scheme && <div className="text-sm text-slate-500">Select a scheme to collect the first instalment.</div>}
        </div>
      </div>
    </Dialog>
  );
}

function SchemeSummary({ s }: { s: Scheme }) {
  const total = Number(s.installment_amount) * s.duration_months;
  return (
    <div className="rounded-lg bg-emerald-50 p-3 text-sm text-emerald-900">
      <div className="font-medium">{money(s.installment_amount)} × {s.duration_months} months = {money(total)}</div>
      <div className="text-xs">{s.scheme_type === 'weight' ? `Saved as ${s.purity?.label ?? ''} gold at each month's rate` : 'Fixed amount savings'} · {bonusText(s)}{s.allow_early_redemption ? ' · early redemption allowed' : ''}</div>
      {s.terms && <div className="mt-1 whitespace-pre-line text-xs text-emerald-800/80">{s.terms}</div>}
    </div>
  );
}

// ------------------------------------------------------------------ scheme plans
function Schemes() {
  const can = useCan();
  const list = useQuery({ queryKey: ['chit-schemes', 'all'], queryFn: () => get<{ data: Scheme[] }>('/chit-schemes').then((r) => r.data) });
  const [e, setE] = useState<Partial<Scheme> | null>(null);
  return (
    <>
      {can('chit.manage') && <div className="mb-3 flex justify-end"><Button onClick={() => setE({ scheme_type: 'amount', bonus_type: 'installments', bonus_value: '1', duration_months: 11, is_active: true, allow_early_redemption: false })} icon={<Plus className="size-4" />}>New scheme</Button></div>}
      {list.isLoading ? <Skeleton className="h-40" /> : !list.data?.length ? <Empty icon={<PiggyBank className="size-6" />} title="No schemes yet" hint="Create a plan such as “Swarna 11+1”: ₹1,000 × 11 months, 1 month bonus." /> : (
        <div className="grid gap-3 md:grid-cols-3">
          {list.data.map((s) => (
            <Card key={s.id} title={<span className="flex items-center gap-2">{s.name}{!s.is_active && <StatusBadge status="inactive" />}</span>}
              actions={can('chit.manage') && <Button size="xs" variant="ghost" onClick={() => setE(s)}>Edit</Button>}>
              <div className="num text-2xl font-semibold">{money(s.installment_amount)}<span className="text-sm font-normal text-slate-500"> / month × {s.duration_months}</span></div>
              <div className="mt-1 flex flex-wrap gap-1.5 text-xs">
                <Badge tone={s.scheme_type === 'weight' ? 'gold' : 'emerald'}>{s.scheme_type === 'weight' ? `Gold weight · ${s.purity?.label ?? ''}` : 'Fixed amount'}</Badge>
                <Badge tone="sky">{bonusText(s)}</Badge>
                <Badge>{s.code}</Badge>
              </div>
              <div className="mt-2 text-xs text-slate-500">{s.active_members ?? 0} running members{s.description ? ` · ${s.description}` : ''}</div>
            </Card>
          ))}
        </div>
      )}
      <SchemeDialog value={e} onClose={() => setE(null)} />
    </>
  );
}

function SchemeDialog({ value, onClose }: { value: Partial<Scheme> | null; onClose: () => void }) {
  const qc = useQueryClient();
  const masters = useMasters();
  const [f, setF] = useState<Partial<Scheme>>({});
  useEffect(() => { if (value) setF(value); }, [value]);
  const gold = useMemo(() => (masters.data?.purities ?? []).filter((p: { metal_id: number }) => masters.data?.metals.find((m) => m.id === p.metal_id)?.code === 'gold'), [masters.data]);
  const m = useMutation({
    mutationFn: () => (f.id ? put(`/chit-schemes/${f.id}`, f) : post('/chit-schemes', f)),
    onSuccess: () => { toast.success('Scheme saved'); qc.invalidateQueries({ queryKey: ['chit-schemes'] }); onClose(); },
    onError: (e) => toast.error(errMsg(e)),
  });
  const set = (p: Partial<Scheme>) => setF({ ...f, ...p });
  const total = Number(f.installment_amount || 0) * Number(f.duration_months || 0);
  return (
    <Dialog open={!!value} onOpenChange={(o) => !o && onClose()} size="lg" title={f.id ? `Edit ${f.name}` : 'New chit scheme'}
      description={f.id ? 'Changes apply to new enrolments only – running memberships keep the terms they joined with.' : undefined}
      footer={<Button loading={m.isPending} onClick={() => m.mutate()}>Save scheme</Button>}>
      <div className="grid gap-3 sm:grid-cols-3">
        <Field label="Scheme name" required className="sm:col-span-2"><Input value={f.name ?? ''} onChange={(e) => set({ name: e.target.value })} placeholder="Swarna Savings 11+1" /></Field>
        <Field label="Code" required hint="Short, unique"><Input value={f.code ?? ''} onChange={(e) => set({ code: e.target.value.toUpperCase() })} placeholder="SS11" /></Field>
        <Field label="Scheme type" required>
          <Select value={f.scheme_type} onChange={(e) => set({ scheme_type: e.target.value as Scheme['scheme_type'] })}>
            <option value="amount">Fixed amount (₹)</option><option value="weight">Gold weight (grams at monthly rate)</option>
          </Select>
        </Field>
        <Field label="Monthly instalment ₹" required><NumInput value={f.installment_amount ?? ''} onChange={(e) => set({ installment_amount: e.target.value })} /></Field>
        <Field label="Duration (months)" required><NumInput value={String(f.duration_months ?? '')} onChange={(e) => set({ duration_months: Number(e.target.value) || 0 })} /></Field>
        {f.scheme_type === 'weight' && (
          <Field label="Gold purity" required hint="Instalments buy this purity">
            <Select value={f.purity_id ?? ''} onChange={(e) => set({ purity_id: Number(e.target.value) || null })} placeholder="Select">
              {gold.map((p: { id: number; label: string }) => <option key={p.id} value={p.id}>{p.label}</option>)}
            </Select>
          </Field>
        )}
        <Field label="Maturity bonus">
          <Select value={f.bonus_type} onChange={(e) => set({ bonus_type: e.target.value as Scheme['bonus_type'] })}>
            <option value="none">No bonus</option><option value="installments">Free instalments (e.g. 11+1)</option>
            <option value="fixed">{f.scheme_type === 'weight' ? 'Fixed grams' : 'Fixed amount ₹'}</option><option value="percent">Percent of savings</option>
          </Select>
        </Field>
        {f.bonus_type !== 'none' && (
          <Field label={f.bonus_type === 'installments' ? 'No. of free instalments' : f.bonus_type === 'percent' ? 'Bonus %' : f.scheme_type === 'weight' ? 'Bonus grams' : 'Bonus ₹'}>
            <NumInput value={f.bonus_value ?? ''} onChange={(e) => set({ bonus_value: e.target.value })} />
          </Field>
        )}
        <div className="flex flex-col justify-end gap-2 sm:col-span-3 sm:flex-row sm:items-center sm:justify-start">
          <Toggle checked={!!f.allow_early_redemption} onChange={(v) => set({ allow_early_redemption: v })} label="Allow redemption before maturity (without bonus)" />
          <Toggle checked={f.is_active ?? true} onChange={(v) => set({ is_active: v })} label="Active – available for new enrolments" />
        </div>
        <Field label="Short description" className="sm:col-span-3"><Input value={f.description ?? ''} onChange={(e) => set({ description: e.target.value })} /></Field>
        <Field label="Terms printed for the customer" className="sm:col-span-3"><Textarea rows={3} value={f.terms ?? ''} onChange={(e) => set({ terms: e.target.value })} /></Field>
        {total > 0 && <div className="rounded-lg bg-slate-50 px-3 py-2 text-sm sm:col-span-3">Customer pays <b>{money(total)}</b> over {f.duration_months} months · {bonusText({ scheme_type: f.scheme_type ?? 'amount', bonus_type: f.bonus_type ?? 'none', bonus_value: String(f.bonus_value ?? '0') })}</div>}
      </div>
    </Dialog>
  );
}
