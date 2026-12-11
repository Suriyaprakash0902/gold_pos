import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { AlertTriangle, Banknote, CheckCircle2, CreditCard, FileDown, Landmark, Plus, Printer, RefreshCcw, ShieldAlert, Smartphone, Trash2, UserPlus } from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { toast } from 'sonner';
import { ApiError, download, errMsg, newIdemKey, post } from '@/lib/api';
import { appUrl } from '@/lib/base';
import { cn, grams, money } from '@/lib/format';
import { useMasters } from '@/lib/hooks';
import { useCan } from '@/store/session';
import { ApprovalChip, RequestApprovalDialog, useApproval } from './approvals';
import { SearchSelect, useDebounced } from './SearchSelect';
import { Button, Dialog, Field, Input, Kbd, NumInput, Select, Toggle } from './ui';

// ------------------------------------------------------------------ types
export type Customer = { id: number; name: string; mobile: string | null; advance_balance: string; balance: string; credit_limit: string; gstin?: string | null; is_walk_in?: boolean; state_code?: string | null };
export type ExItem = { key: string; metal_id: number | ''; description: string; gross_weight: string; stone_weight: string; tested_fineness: string; deduction_type: 'none' | 'percent' | 'grams'; deduction_value: string; testing_charge: string; melting_charge: string; other_deduction: string; rate_basis: 'fine' | 'purity'; purity_id?: number | '' };
export type Tender = { key: string; method: 'cash' | 'card' | 'upi' | 'bank' | 'cheque'; amount: string; reference_no: string };
export type Totals = Record<string, string> & { invoice_total: string; net_payable: string; excess_credit: string; taxable_amount: string; tax_amount: string; exchange_credit: string };
export type Preview = {
  intra_state: boolean;
  lines: (Record<string, string> & { item_name: string; purity_label: string; rate_overridden: boolean; system_rate: string; rate_source: string })[];
  exchange_items: Record<string, string>[];
  chits?: { id: number; enrollment_number: string; value: string; bonus: string; applied: string; to_advance: string }[];
  totals: Totals;
  approvals: { discount_percent: string; discount_amount: string; discount_needs_approval: boolean; rate_override_percent: string; rate_override_needs_approval: boolean; limits: { max_discount_percent: string; max_rate_override_percent: string } };
  warnings: string[];
};

export const blankEx = (metalId: number | '' = ''): ExItem => ({ key: newIdemKey(), metal_id: metalId, description: '', gross_weight: '', stone_weight: '', tested_fineness: '', deduction_type: 'percent', deduction_value: '0', testing_charge: '0', melting_charge: '0', other_deduction: '0', rate_basis: 'fine' });
export const exPayload = (items: ExItem[]) => items.filter((i) => i.metal_id && Number(i.gross_weight) > 0).map(({ key: _k, purity_id, ...i }) => ({ ...i, purity_id: purity_id || undefined }));
const add = (a: string, b: string) => (Math.round((Number(a || 0) + Number(b || 0)) * 100) / 100).toFixed(2);
const sub = (a: string, b: string) => (Math.round((Number(a || 0) - Number(b || 0)) * 100) / 100).toFixed(2);

// ------------------------------------------------------------------ live preview (server is the source of truth)
export function usePreview(body: Record<string, unknown> | null) {
  const dbody = useDebounced(body, 220);
  const key = JSON.stringify(dbody);
  return useQuery({
    queryKey: ['sale-preview', key],
    queryFn: () => post<{ data: Preview }>('/sales/preview', dbody).then((r) => r.data),
    enabled: !!dbody && Array.isArray(dbody.items) && (dbody.items as unknown[]).length > 0,
    placeholderData: keepPreviousData,
    retry: false,
    staleTime: 5_000,
  });
}

// ------------------------------------------------------------------ customer
export function CustomerPicker({ value, onChange, autoFocus }: { value: Customer | null; onChange: (c: Customer | null) => void; autoFocus?: boolean }) {
  const [create, setCreate] = useState<string | null>(null);
  const can = useCan();
  return (
    <>
      <SearchSelect<Customer> endpoint="/customers" value={value} onChange={onChange} autoFocus={autoFocus} placeholder="Walk-in customer · search name / mobile"
        render={(c) => <div className="flex justify-between gap-2"><span className="font-medium">{c.name}</span><span className="num text-xs text-slate-500">{c.mobile}</span></div>}
        renderSelected={(c) => <span className="font-medium text-slate-800">{c.name} <span className="text-xs text-slate-500">{c.mobile}</span></span>}
        onCreate={can('customers.manage') ? (q) => setCreate(q) : undefined} createLabel="New customer" />
      <QuickCustomerDialog initial={create} onClose={() => setCreate(null)} onCreated={(c) => { onChange(c); setCreate(null); }} />
    </>
  );
}

export function QuickCustomerDialog({ initial, onClose, onCreated }: { initial: string | null; onClose: () => void; onCreated: (c: Customer) => void }) {
  const [f, setF] = useState({ name: '', mobile: '', gstin: '', address: '', city: '' });
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  useEffect(() => {
    if (initial !== null) setF({ name: /^\d+$/.test(initial) ? '' : initial, mobile: /^\d+$/.test(initial) ? initial : '', gstin: '', address: '', city: '' });
  }, [initial]);
  const m = useMutation({
    mutationFn: () => post<{ data: Customer }>('/customers', { ...f, gstin: f.gstin || undefined, mobile: f.mobile || undefined }),
    onSuccess: (r) => { toast.success('Customer added'); onCreated(r.data); },
    onError: (e) => { if (e instanceof ApiError) setErrors(e.errors ?? {}); toast.error(errMsg(e)); },
  });
  return (
    <Dialog open={initial !== null} onOpenChange={(o) => !o && onClose()} title="New customer" size="sm"
      footer={<><Button variant="ghost" onClick={onClose}>Cancel</Button><Button loading={m.isPending} onClick={() => m.mutate()} icon={<UserPlus className="size-4" />}>Save customer</Button></>}>
      <div className="grid gap-3">
        <Field label="Name" required error={errors.name?.[0]}><Input autoFocus value={f.name} onChange={(e) => setF({ ...f, name: e.target.value })} /></Field>
        <Field label="Mobile" error={errors.mobile?.[0]} hint="10-digit, used for search & duplicates"><Input inputMode="numeric" maxLength={10} value={f.mobile} onChange={(e) => setF({ ...f, mobile: e.target.value.replace(/\D/g, '') })} /></Field>
        <Field label="GSTIN (optional)" error={errors.gstin?.[0]}><Input value={f.gstin} onChange={(e) => setF({ ...f, gstin: e.target.value.toUpperCase() })} maxLength={15} /></Field>
        <div className="grid grid-cols-2 gap-3">
          <Field label="City"><Input value={f.city} onChange={(e) => setF({ ...f, city: e.target.value })} /></Field>
          <Field label="Address"><Input value={f.address} onChange={(e) => setF({ ...f, address: e.target.value })} /></Field>
        </div>
      </div>
    </Dialog>
  );
}

// ------------------------------------------------------------------ old gold / silver exchange editor
export function ExchangeEditor({ items, onChange, preview, defaultMetalId }: { items: ExItem[]; onChange: (i: ExItem[]) => void; preview?: Record<string, string>[]; defaultMetalId?: number }) {
  const masters = useMasters();
  const metals = masters.data?.metals ?? [];
  const set = (k: string, patch: Partial<ExItem>) => onChange(items.map((i) => (i.key === k ? { ...i, ...patch } : i)));
  return (
    <div className="space-y-2">
      {items.map((it, idx) => {
        const p = preview?.[idx];
        return (
          <div key={it.key} className="rounded-lg border border-slate-200 p-2.5">
            <div className="grid grid-cols-2 gap-2 sm:grid-cols-6">
              <Field label="Metal"><Select value={it.metal_id} onChange={(e) => set(it.key, { metal_id: Number(e.target.value) || '' })} placeholder="Select">{metals.map((m) => <option key={m.id} value={m.id}>{m.name}</option>)}</Select></Field>
              <Field label="Description" className="col-span-2"><Input value={it.description} onChange={(e) => set(it.key, { description: e.target.value })} placeholder="Old chain, bangle…" /></Field>
              <Field label="Gross wt"><NumInput suffix="g" value={it.gross_weight} onChange={(e) => set(it.key, { gross_weight: e.target.value })} /></Field>
              <Field label="Stone wt"><NumInput suffix="g" value={it.stone_weight} onChange={(e) => set(it.key, { stone_weight: e.target.value })} /></Field>
              <Field label="Tested fineness" hint="e.g. 916, 875"><NumInput value={it.tested_fineness} onChange={(e) => set(it.key, { tested_fineness: e.target.value })} /></Field>
              <Field label="Melting loss %"><NumInput value={it.deduction_value} onChange={(e) => set(it.key, { deduction_type: 'percent', deduction_value: e.target.value })} /></Field>
              <Field label="Testing ₹"><NumInput value={it.testing_charge} onChange={(e) => set(it.key, { testing_charge: e.target.value })} /></Field>
              <Field label="Melting ₹"><NumInput value={it.melting_charge} onChange={(e) => set(it.key, { melting_charge: e.target.value })} /></Field>
              <Field label="Other deduction ₹"><NumInput value={it.other_deduction} onChange={(e) => set(it.key, { other_deduction: e.target.value })} /></Field>
              <div className="col-span-2 flex items-end justify-between gap-2">
                <div className="num text-xs text-slate-600">
                  {p ? <>Fine <b>{grams(p.fine_weight)}</b> × {money(p.rate)} = <b className="text-emerald-700">{money(p.credit_amount)}</b></> : <span className="text-slate-400">Credit shows after weight & fineness</span>}
                </div>
                <Button size="xs" variant="ghost" className="text-red-600" onClick={() => onChange(items.filter((i) => i.key !== it.key))} aria-label="Remove old item"><Trash2 className="size-3.5" /></Button>
              </div>
            </div>
          </div>
        );
      })}
      <Button size="sm" variant="outline" icon={<Plus className="size-4" />} onClick={() => onChange([...items, blankEx(defaultMetalId ?? metals[0]?.id ?? '')])}>Add old item</Button>
    </div>
  );
}

// ------------------------------------------------------------------ payments
const methods = [
  { m: 'cash', label: 'Cash', icon: <Banknote className="size-4" /> },
  { m: 'card', label: 'Card', icon: <CreditCard className="size-4" /> },
  { m: 'upi', label: 'UPI', icon: <Smartphone className="size-4" /> },
  { m: 'bank', label: 'Bank', icon: <Landmark className="size-4" /> },
] as const;

export function PaymentPanel({ due, tenders, onChange }: { due: string; tenders: Tender[]; onChange: (t: Tender[]) => void }) {
  const paid = tenders.reduce((s, t) => add(s, t.amount), '0');
  const remaining = sub(due, paid);
  const addTender = (method: Tender['method']) => {
    const existing = tenders.find((t) => t.method === method);
    const amt = Number(remaining) > 0 ? remaining : '';
    if (existing) onChange(tenders.map((t) => (t === existing ? { ...t, amount: add(t.amount, amt || '0') } : t)));
    else onChange([...tenders, { key: newIdemKey(), method, amount: amt, reference_no: '' }]);
  };
  return (
    <div className="space-y-2">
      <div className="grid grid-cols-4 gap-1.5">
        {methods.map((x) => (
          <button key={x.m} type="button" onClick={() => addTender(x.m)}
            className={cn('flex flex-col items-center gap-0.5 rounded-lg border py-2 text-xs font-medium transition', tenders.some((t) => t.method === x.m) ? 'border-emerald-600 bg-emerald-50 text-emerald-800' : 'border-slate-200 text-slate-600 hover:border-slate-300 hover:bg-slate-50')}>
            {x.icon}{x.label}
          </button>
        ))}
      </div>
      {tenders.map((t) => (
        <div key={t.key} className="flex items-center gap-1.5">
          <span className="w-12 text-xs font-semibold uppercase text-slate-500">{t.method}</span>
          <NumInput className="h-8" value={t.amount} onChange={(e) => onChange(tenders.map((x) => (x.key === t.key ? { ...x, amount: e.target.value } : x)))} />
          {t.method !== 'cash' && <Input className="h-8" placeholder="Txn / ref no." value={t.reference_no} onChange={(e) => onChange(tenders.map((x) => (x.key === t.key ? { ...x, reference_no: e.target.value } : x)))} invalid={!t.reference_no} />}
          <button className="rounded p-1 text-slate-400 hover:bg-red-50 hover:text-red-600" onClick={() => onChange(tenders.filter((x) => x.key !== t.key))} aria-label="Remove payment"><Trash2 className="size-3.5" /></button>
        </div>
      ))}
      <div className="flex justify-between text-sm">
        <span className="text-slate-500">Paid {money(paid)}</span>
        <span className={cn('num font-semibold', Number(remaining) > 0 ? 'text-amber-700' : Number(remaining) < 0 ? 'text-red-600' : 'text-emerald-700')}>
          {Number(remaining) > 0 ? `Balance ${money(remaining)}` : Number(remaining) < 0 ? `Excess ${money(-Number(remaining))} – reduce` : 'Fully paid ✓'}
        </span>
      </div>
    </div>
  );
}

// ------------------------------------------------------------------ totals
export function TotalsPanel({ p, loading }: { p?: Preview; loading?: boolean }) {
  const t = p?.totals;
  const row = (l: string, v?: string, cls = '') => (
    <div className={cn('flex justify-between py-0.5', cls)}><span className="text-slate-500">{l}</span><span className="num">{money(v ?? '0')}</span></div>
  );
  return (
    <div className={cn('text-sm transition', loading && 'opacity-60')}>
      {row('Metal value', t?.metal_value)}
      {row('VA / wastage', t?.va_amount)}
      {row('Making charges', t?.making_amount)}
      {Number(t?.stone_charge) > 0 && row('Stone charges', t?.stone_charge)}
      {Number(t?.other_charges) > 0 && row('Hallmark / other', t?.other_charges)}
      {Number(t?.discount_amount) > 0 && row('Discount', `-${t?.discount_amount}`, 'text-red-600')}
      <div className="my-1 border-t border-dashed border-slate-200" />
      {row('Taxable value', t?.taxable_amount, 'font-medium')}
      {p?.intra_state === false ? row('IGST', t?.igst_amount) : <>{row('CGST', t?.cgst_amount)}{row('SGST', t?.sgst_amount)}</>}
      {Number(t?.round_off) !== 0 && row('Round off', t?.round_off)}
      <div className="mt-1 flex justify-between border-t border-slate-200 pt-1 font-semibold"><span>Invoice total</span><span className="num">{money(t?.invoice_total ?? '0')}</span></div>
      {Number(t?.exchange_credit) > 0 && row('Less: old gold credit', `-${t?.exchange_credit}`, 'text-emerald-700')}
      {Number(t?.chit_applied) > 0 && row('Less: chit scheme', `-${t?.chit_applied}`, 'text-emerald-700')}
      {Number(t?.advance_applied) > 0 && row('Less: advance', `-${t?.advance_applied}`, 'text-emerald-700')}
      {Number(t?.chit_to_advance) > 0 && <div className="mt-1 rounded bg-emerald-50 px-2 py-1 text-xs text-emerald-800">Chit balance {money(t?.chit_to_advance)} will be kept as customer advance.</div>}
    </div>
  );
}

// ------------------------------------------------------------------ approval banners
type Need = { type: 'discount' | 'rate_override'; percent: string; amount?: string };
export function ApprovalGate({ preview, ids, setIds }: { preview?: Preview; ids: { discount?: number; rate_override?: number }; setIds: (v: { discount?: number; rate_override?: number }) => void }) {
  const [asking, setAsking] = useState<Need | null>(null);
  const d = useApproval(ids.discount);
  const r = useApproval(ids.rate_override);
  const a = preview?.approvals;
  if (!a) return null;
  const items: { need: Need; show: boolean; appr?: typeof d.data; label: string; limit: string }[] = [
    { need: { type: 'discount', percent: a.discount_percent, amount: a.discount_amount }, show: a.discount_needs_approval, appr: d.data, label: `Discount ${a.discount_percent}%`, limit: a.limits.max_discount_percent },
    { need: { type: 'rate_override', percent: a.rate_override_percent }, show: a.rate_override_needs_approval, appr: r.data, label: `Rate changed by ${a.rate_override_percent}%`, limit: a.limits.max_rate_override_percent },
  ];
  return (
    <>
      {items.filter((i) => i.show).map((i) => {
        const covered = i.appr?.status === 'approved' && Number(i.appr.payload?.percent) >= Number(i.need.percent);
        return (
          <div key={i.need.type} className={cn('flex flex-wrap items-center gap-2 rounded-lg px-3 py-2 text-sm', covered ? 'bg-emerald-50' : 'bg-amber-50')}>
            <ShieldAlert className={cn('size-4', covered ? 'text-emerald-600' : 'text-amber-600')} />
            <span className="flex-1"><b>{i.label}</b> {covered ? 'approved' : `is above your limit (${Number(i.limit)}%)`}</span>
            <ApprovalChip a={i.appr} />
            {(!i.appr || i.appr.status !== 'pending') && !covered && (
              <Button size="xs" variant="gold" onClick={() => setAsking(i.need)}>Request approval</Button>
            )}
          </div>
        );
      })}
      {asking && (
        <RequestApprovalDialog open type={asking.type} percent={asking.percent} amount={asking.amount} onClose={() => setAsking(null)}
          onCreated={(ap) => setIds({ ...ids, [asking.type]: ap.id })} />
      )}
    </>
  );
}

export const approvalsReady = (p: Preview | undefined, ids: { discount?: number; rate_override?: number }, d?: { status: string; payload: Record<string, unknown> } | null, r?: { status: string; payload: Record<string, unknown> } | null) => {
  if (!p) return false;
  const ok = (need: boolean, pct: string, a?: { status: string; payload: Record<string, unknown> } | null) => !need || (a?.status === 'approved' && Number(a.payload?.percent) >= Number(pct));
  void ids;
  return ok(p.approvals.discount_needs_approval, p.approvals.discount_percent, d) && ok(p.approvals.rate_override_needs_approval, p.approvals.rate_override_percent, r);
};

// ------------------------------------------------------------------ checkout
export function useCheckout(endpoint: '/sales' | '/sales/quick', onDone: (sale: SaleResult) => void) {
  const keyRef = useRef(newIdemKey()); // one key per bill → retries / double clicks are de-duplicated
  const qc = useQueryClient();
  const m = useMutation({
    mutationFn: (body: Record<string, unknown>) => post<{ data: SaleResult; message: string }>(endpoint, body, keyRef.current),
    onSuccess: (r) => {
      toast.success(r.message);
      keyRef.current = newIdemKey();
      qc.invalidateQueries({ queryKey: ['table'] });
      qc.invalidateQueries({ queryKey: ['search'] });
      qc.invalidateQueries({ queryKey: ['pos-chits'] });
      qc.invalidateQueries({ queryKey: ['chits'] });
      onDone(r.data);
    },
    onError: (e) => {
      // A failed attempt frees the key server-side; keep it so a network retry stays idempotent.
      toast.error(errMsg(e), { duration: 6000 });
    },
  });
  return m;
}

export type SaleResult = { id: number; invoice_number: string; invoice_total: string; net_payable: string; paid_amount: string; balance_due: string; excess_amount: string; excess_settlement: string | null };

export function SaleSuccessDialog({ sale, onNew }: { sale: SaleResult | null; onNew: () => void }) {
  const can = useCan();
  const ref = useRef<HTMLButtonElement>(null);
  useEffect(() => { if (sale) setTimeout(() => ref.current?.focus(), 50); }, [sale]);
  const print = (format: string) => window.open(appUrl(`/sales/${sale!.id}/print?format=${format}&auto=1`), '_blank', 'noopener');
  return (
    <Dialog open={!!sale} onOpenChange={(o) => !o && onNew()} title="Bill saved" size="sm">
      {sale && (
        <div className="space-y-4 text-center">
          <CheckCircle2 className="mx-auto size-12 text-emerald-600" />
          <div>
            <div className="text-sm text-slate-500">Invoice</div>
            <div className="text-lg font-semibold">{sale.invoice_number}</div>
            <div className="num mt-1 text-2xl font-bold text-emerald-800">{money(sale.invoice_total)}</div>
            {Number(sale.balance_due) > 0 && <div className="mt-1 text-sm font-medium text-amber-700">Balance due {money(sale.balance_due)}</div>}
            {Number(sale.excess_amount) > 0 && <div className="mt-1 text-sm text-emerald-700">Excess {money(sale.excess_amount)} {sale.excess_settlement === 'payout' ? 'paid out in cash' : 'added to customer advance'}</div>}
          </div>
          {can('sales.print') && (
            <div className="grid grid-cols-3 gap-2">
              <Button variant="outline" onClick={() => print('a4')} icon={<Printer className="size-4" />}>A4</Button>
              <Button variant="outline" onClick={() => print('a5')} icon={<Printer className="size-4" />}>A5</Button>
              <Button variant="outline" onClick={() => print('thermal')} icon={<Printer className="size-4" />}>80mm</Button>
              <Button variant="ghost" className="col-span-3" onClick={() => download(`/sales/${sale.id}/pdf`, { format: 'a4' }, `${sale.invoice_number}.pdf`)} icon={<FileDown className="size-4" />}>Download PDF</Button>
            </div>
          )}
          <Button ref={ref} size="lg" className="w-full" onClick={onNew} icon={<RefreshCcw className="size-4" />}>Next customer <Kbd>Enter</Kbd></Button>
        </div>
      )}
    </Dialog>
  );
}

export function Warnings({ list, error }: { list?: string[]; error?: unknown }) {
  const msgs = useMemo(() => [...(error ? [errMsg(error)] : []), ...(list ?? [])], [list, error]);
  if (!msgs.length) return null;
  return (
    <div className="space-y-1">
      {msgs.map((m, i) => <div key={i} className="flex items-start gap-2 rounded-md bg-red-50 px-3 py-2 text-sm text-red-700"><AlertTriangle className="mt-0.5 size-4 shrink-0" />{m}</div>)}
    </div>
  );
}

export function ExcessChoice({ excess, value, onChange, customer }: { excess: string; value: 'payout' | 'advance' | ''; onChange: (v: 'payout' | 'advance') => void; customer: Customer | null }) {
  const can = useCan();
  return (
    <div className="rounded-lg bg-emerald-50 p-3 text-sm">
      <div className="font-medium text-emerald-900">Old metal credit exceeds the bill by {money(excess)}</div>
      <div className="mt-2 flex gap-2">
        <Button size="sm" variant={value === 'advance' ? 'primary' : 'outline'} disabled={!customer} onClick={() => onChange('advance')}>Keep as customer advance</Button>
        <Button size="sm" variant={value === 'payout' ? 'primary' : 'outline'} disabled={!can('exchange.payout')} onClick={() => onChange('payout')}>Pay cash</Button>
      </div>
      {!customer && <div className="mt-1 text-xs text-emerald-800">Select a customer to keep it as advance.</div>}
    </div>
  );
}

export function CreditToggle({ value, onChange, customer, balance }: { value: boolean; onChange: (v: boolean) => void; customer: Customer | null; balance: string }) {
  if (Number(balance) <= 0) return null;
  return (
    <div className="rounded-md bg-amber-50 px-3 py-2 text-sm">
      <Toggle checked={value} onChange={onChange} disabled={!customer} label={<span>Credit sale – keep <b>{money(balance)}</b> as due{!customer && ' (select a customer)'}</span>} />
    </div>
  );
}
