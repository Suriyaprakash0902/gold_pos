import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { ArrowLeft, Ban, FileDown, HandCoins, Printer, Undo2 } from 'lucide-react';
import { useMemo, useState } from 'react';
import { Link, useParams, useSearchParams } from 'react-router-dom';
import { toast } from 'sonner';
import { ApprovalChip, useApproval } from '@/components/approvals';
import { PaymentPanel, type Tender } from '@/components/billing';
import { Badge, Button, Card, Dialog, Field, KV, NumInput, PageHeader, Select, Skeleton, StatusBadge, Textarea } from '@/components/ui';
import { download, errMsg, get, newIdemKey, post } from '@/lib/api';
import { appUrl } from '@/lib/base';
import { dateTime, grams, label, money } from '@/lib/format';
import { useCan } from '@/store/session';

type Item = Record<string, string> & { id: number; line_no: number; item_name: string; product_tag_id: number | null; huid: string | null };
type Sale = Record<string, string> & { id: number; status: string; print_count: number; items: Item[]; payments: { id: number; payment_number: string; direction: string; method: string; amount: string; reference_no: string | null; paid_at: string }[];
  customer: { id: number; name: string; mobile: string; is_walk_in: boolean } | null; cashier: { name: string }; returns: { id: number; return_number: string; settlement: string; total_amount: string; created_at: string; reason: string }[];
  exchanges: { id: number; exchange_number: string; credit_amount: string; items: { description: string; recoverable_weight: string; tested_fineness: string; credit_amount: string }[] }[] };

export default function SaleDetail() {
  const { id } = useParams();
  const [sp] = useSearchParams();
  const can = useCan();
  const qc = useQueryClient();
  const q = useQuery({ queryKey: ['sale', id], queryFn: () => get<{ data: Sale }>(`/sales/${id}`).then((r) => r.data) });
  const s = q.data;
  const [cancel, setCancel] = useState(false);
  const [collect, setCollect] = useState(false);
  const [ret, setRet] = useState(false);
  const [pendingCancel, setPendingCancel] = useState<number | null>(sp.get('action') === 'sale_cancel' ? Number(sp.get('approval')) : null);
  const approval = useApproval(pendingCancel);
  const refresh = () => { qc.invalidateQueries({ queryKey: ['sale', id] }); qc.invalidateQueries({ queryKey: ['table'] }); };

  if (q.isLoading || !s) return <div className="p-6"><Skeleton className="h-96" /></div>;
  const print = (format: string) => window.open(appUrl(`/sales/${s.id}/print?format=${format}&auto=1`), '_blank', 'noopener');
  const canReturn = ['finalized', 'partially_returned'].includes(s.status) && can('sales.return');
  return (
    <div className="mx-auto max-w-6xl p-4 lg:p-6">
      <PageHeader back={<Link to="/sales" className="mb-1 inline-flex items-center gap-1 text-xs text-slate-500 hover:text-slate-800"><ArrowLeft className="size-3" />Sales</Link>}
        title={<span className="flex items-center gap-2">{s.invoice_number ?? s.quotation_number}<StatusBadge status={s.status} />{s.sale_type === 'quick' && <Badge tone="gold">Quick sale</Badge>}</span>}
        subtitle={`${dateTime(s.finalized_at ?? s.created_at)} · ${s.cashier?.name} · printed ${s.print_count}×`}
        actions={<>
          {can('sales.print', 'sales.reprint') && <>
            <Button variant="outline" onClick={() => print('a4')} icon={<Printer className="size-4" />}>{s.print_count ? 'Reprint' : 'Print'}</Button>
            <Select className="h-9 w-28" value="" onChange={(e) => e.target.value && print(e.target.value)} aria-label="Other formats"><option value="">Format…</option><option value="a5">A5</option><option value="thermal">80mm</option></Select>
            <Button variant="ghost" onClick={() => download(`/sales/${s.id}/pdf`, { format: 'a4' }, 'invoice.pdf')} icon={<FileDown className="size-4" />}>PDF</Button>
          </>}
          {Number(s.balance_due) > 0 && can('payments.collect') && <Button onClick={() => setCollect(true)} icon={<HandCoins className="size-4" />}>Collect due</Button>}
          {canReturn && <Button variant="outline" onClick={() => setRet(true)} icon={<Undo2 className="size-4" />}>Return</Button>}
          {s.status === 'finalized' && <Button variant="outline" className="border-red-200 text-red-600 hover:bg-red-50" onClick={() => setCancel(true)} icon={<Ban className="size-4" />}>{can('sales.cancel') ? 'Cancel invoice' : 'Request cancellation'}</Button>}
        </>} />
      {pendingCancel && approval.data && s.status === 'finalized' && (
        <div className="mb-4 flex flex-wrap items-center gap-3 rounded-lg bg-amber-50 px-4 py-3 text-sm">
          <span className="flex-1">Cancellation request #{pendingCancel}</span><ApprovalChip a={approval.data} />
          {approval.data.status === 'approved' && <CompleteCancel saleId={s.id} approvalId={pendingCancel} reason={approval.data.reason} onDone={() => { setPendingCancel(null); refresh(); }} />}
        </div>
      )}
      {s.status === 'cancelled' && <div className="mb-4 rounded-lg bg-red-50 px-4 py-3 text-sm text-red-700">Cancelled on {dateTime(s.cancelled_at)} – {s.cancel_reason}</div>}

      <div className="grid gap-4 lg:grid-cols-3">
        <Card title="Items" className="lg:col-span-2" bodyClass="p-0">
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead className="bg-slate-50 text-xs uppercase text-slate-500"><tr>{['Item', 'Purity', 'Gross', 'Net', 'Rate', 'Metal', 'VA', 'Making', 'Disc', 'Total'].map((h) => <th key={h} className="px-3 py-2 text-left">{h}</th>)}</tr></thead>
              <tbody className="divide-y divide-slate-100">
                {s.items.map((i) => (
                  <tr key={i.id}>
                    <td className="px-3 py-2"><div className="font-medium">{i.item_name}</div><div className="text-xs text-slate-500">{i.hsn_code}{i.huid && ` · HUID ${i.huid}`}{Number(i.returned_net_weight) > 0 && <span className="text-orange-600"> · returned {grams(i.returned_net_weight)}</span>}</div></td>
                    <td className="px-3">{i.purity_label}</td><td className="num px-3">{grams(i.gross_weight)}</td><td className="num px-3">{grams(i.net_weight)}</td>
                    <td className="num px-3">{money(i.rate)}{i.rate_overridden && <Badge tone="gold" className="ml-1">changed</Badge>}</td>
                    <td className="num px-3">{money(i.metal_value)}</td><td className="num px-3">{money(i.va_amount)}</td><td className="num px-3">{money(i.making_amount)}</td>
                    <td className="num px-3 text-red-600">{Number(i.discount_amount) ? money(i.discount_amount) : '—'}</td><td className="num px-3 font-medium">{money(i.line_total)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </Card>
        <div className="space-y-4">
          <Card title="Customer"><div className="font-medium">{s.customer?.name}</div><div className="text-sm text-slate-500">{s.customer?.mobile}</div>{s.customer && !s.customer.is_walk_in && <Link className="text-xs text-emerald-700 hover:underline" to={`/customers/${s.customer.id}`}>View ledger →</Link>}</Card>
          <Card title="Totals">
            <KV cols={2} items={[
              ['Taxable', money(s.taxable_amount)], [s.intra_state ? 'CGST + SGST' : 'IGST', money(s.tax_amount)], ['Round off', money(s.round_off)], ['Invoice total', <b key="t">{money(s.invoice_total)}</b>],
              ['Old gold credit', money(s.exchange_credit)], ['Chit redeemed', money(s.chit_applied)], ['Advance used', money(s.advance_applied)], ['Paid', money(s.paid_amount)], ['Balance due', <b key="d" className="text-amber-700">{money(s.balance_due)}</b>],
              ...(s.cogs_amount !== undefined ? [['Cost (COGS)', money(s.cogs_amount)] as [string, string]] : []), ...(Number(s.returned_amount) ? [['Returned', money(s.returned_amount)] as [string, string]] : []),
            ]} />
          </Card>
          <Card title="Payments">
            {s.payments.map((p) => <div key={p.id} className="flex justify-between text-sm"><span>{label(p.method)} {p.direction === 'out' && <Badge tone="red">refund</Badge>}<span className="text-xs text-slate-400"> {p.reference_no}</span></span><span className="num">{money(p.amount)}</span></div>)}
            {!s.payments.length && <div className="text-sm text-slate-400">No payments</div>}
          </Card>
          {s.exchanges.length > 0 && <Card title="Old gold / silver received">{s.exchanges.map((e) => <div key={e.id} className="text-sm"><div className="font-medium">{e.exchange_number} · {money(e.credit_amount)}</div>{e.items.map((i, n) => <div key={n} className="text-xs text-slate-500">{i.description}: {grams(i.recoverable_weight)} @ {Number(i.tested_fineness)}</div>)}</div>)}</Card>}
          {s.returns.length > 0 && <Card title="Returns / credit notes">{s.returns.map((r) => <div key={r.id} className="text-sm"><div className="flex justify-between font-medium"><span>{r.return_number}</span><span className="num">{money(r.total_amount)}</span></div><div className="text-xs text-slate-500">{label(r.settlement)} · {r.reason}</div></div>)}</Card>}
        </div>
      </div>
      <CancelDialog open={cancel} sale={s} onClose={() => setCancel(false)} onPending={(aid) => setPendingCancel(aid)} onDone={refresh} />
      <CollectDialog open={collect} sale={s} onClose={() => setCollect(false)} onDone={refresh} />
      <ReturnDialog open={ret} sale={s} onClose={() => setRet(false)} onDone={refresh} />
    </div>
  );
}

function CompleteCancel({ saleId, approvalId, reason, onDone }: { saleId: number; approvalId: number; reason: string; onDone: () => void }) {
  const m = useMutation({ mutationFn: () => post<{ message: string }>(`/sales/${saleId}/cancel`, { reason, approval_id: approvalId }), onSuccess: (r) => { toast.success(r.message); onDone(); }, onError: (e) => toast.error(errMsg(e)) });
  return <Button size="sm" variant="danger" loading={m.isPending} onClick={() => m.mutate()}>Complete cancellation</Button>;
}

function CancelDialog({ open, sale, onClose, onPending, onDone }: { open: boolean; sale: Sale; onClose: () => void; onPending: (id: number) => void; onDone: () => void }) {
  const [reason, setReason] = useState('');
  const can = useCan();
  const m = useMutation({
    mutationFn: () => post<{ message: string; status: string; approval_id?: number }>(`/sales/${sale.id}/cancel`, { reason }),
    onSuccess: (r) => { toast.success(r.message); if (r.approval_id) onPending(r.approval_id); onDone(); onClose(); },
    onError: (e) => toast.error(errMsg(e)),
  });
  return (
    <Dialog open={open} onOpenChange={(o) => !o && onClose()} size="sm" title={can('sales.cancel') ? 'Cancel invoice' : 'Request cancellation'}
      description={can('sales.cancel') ? 'Stock returns to inventory and all payments are refunded. Old gold credit moves to customer advance.' : 'A manager must approve. You will complete it here after approval.'}
      footer={<><Button variant="ghost" onClick={onClose}>Back</Button><Button variant="danger" loading={m.isPending} disabled={reason.trim().length < 5} onClick={() => m.mutate()}>{can('sales.cancel') ? 'Cancel invoice' : 'Send request'}</Button></>}>
      <Field label="Reason" required hint="Minimum 5 characters"><Textarea autoFocus value={reason} onChange={(e) => setReason(e.target.value)} /></Field>
    </Dialog>
  );
}

function CollectDialog({ open, sale, onClose, onDone }: { open: boolean; sale: Sale; onClose: () => void; onDone: () => void }) {
  const [tenders, setTenders] = useState<Tender[]>([]);
  const key = useMemo(() => newIdemKey(), [open]); // eslint-disable-line react-hooks/exhaustive-deps
  const m = useMutation({
    mutationFn: () => post<{ message: string }>(`/sales/${sale.id}/collect`, { payments: tenders.map((t) => ({ method: t.method, amount: t.amount, reference_no: t.reference_no || undefined })) }, key),
    onSuccess: (r) => { toast.success(r.message); setTenders([]); onDone(); onClose(); },
    onError: (e) => toast.error(errMsg(e)),
  });
  return (
    <Dialog open={open} onOpenChange={(o) => !o && onClose()} size="sm" title={`Collect due – ${money(sale.balance_due)}`}
      footer={<><Button variant="ghost" onClick={onClose}>Cancel</Button><Button loading={m.isPending} disabled={!tenders.length} onClick={() => m.mutate()}>Receive payment</Button></>}>
      <PaymentPanel due={sale.balance_due} tenders={tenders} onChange={setTenders} />
    </Dialog>
  );
}

function ReturnDialog({ open, sale, onClose, onDone }: { open: boolean; sale: Sale; onClose: () => void; onDone: () => void }) {
  const can = useCan();
  const [sel, setSel] = useState<Record<number, string>>({});
  const [reason, setReason] = useState('');
  const [settlement, setSettlement] = useState<'credit_note' | 'refund' | 'adjust_due'>('credit_note');
  const [method, setMethod] = useState('cash');
  const [approvalId, setApprovalId] = useState<number | null>(null);
  const appr = useApproval(approvalId);
  const items = Object.entries(sel).filter(([, w]) => Number(w) > 0).map(([sid, w]) => ({ sale_item_id: Number(sid), net_weight: w }));
  const key = useMemo(() => newIdemKey(), [open, approvalId]); // eslint-disable-line react-hooks/exhaustive-deps
  const pv = useQuery({ queryKey: ['ret-pv', sale.id, JSON.stringify(items)], queryFn: () => post<{ data: { total: string; taxable: string; tax: string } }>(`/sales/${sale.id}/returns/preview`, { items }).then((r) => r.data), enabled: open && items.length > 0, retry: false });
  const m = useMutation({
    mutationFn: () => post<{ message: string; status: string; approval_id?: number }>(`/sales/${sale.id}/returns`, { items, reason, settlement, refund_method: settlement === 'refund' ? method : undefined, approval_id: approvalId ?? undefined }, key),
    onSuccess: (r) => { toast.success(r.message); if (r.status === 'pending' && r.approval_id) { setApprovalId(r.approval_id); return; } setSel({}); setApprovalId(null); onDone(); onClose(); },
    onError: (e) => toast.error(errMsg(e)),
  });
  const needsApproval = settlement === 'refund' && !can('sales.refund');
  return (
    <Dialog open={open} onOpenChange={(o) => !o && onClose()} size="lg" title="Sales return" description="Amounts are pro-rated from the original invoice – never repriced at today's rate. Returned stock waits for inspection."
      footer={<><Button variant="ghost" onClick={onClose}>Close</Button>
        <Button loading={m.isPending} disabled={!items.length || reason.trim().length < 3 || !!pv.error || (approvalId !== null && appr.data?.status !== 'approved')} onClick={() => m.mutate()}>
          {approvalId && appr.data?.status === 'approved' ? 'Complete refund' : needsApproval ? 'Request refund approval' : 'Save return'}</Button></>}>
      <table className="mb-3 w-full text-sm">
        <thead className="text-xs uppercase text-slate-500"><tr><th className="text-left">Item</th><th className="text-right">Sold</th><th className="text-right">Already returned</th><th className="w-36 text-right">Return net wt</th></tr></thead>
        <tbody className="divide-y divide-slate-100">
          {sale.items.map((i) => {
            const rem = (Number(i.net_weight) - Number(i.returned_net_weight)).toFixed(3);
            return (
              <tr key={i.id}>
                <td className="py-1.5">{i.item_name}{i.product_tag_id && <Badge className="ml-1">tagged – full only</Badge>}</td>
                <td className="num text-right">{grams(i.net_weight)}</td><td className="num text-right">{grams(i.returned_net_weight)}</td>
                <td className="py-1">{Number(rem) <= 0 ? <span className="block text-right text-xs text-slate-400">Fully returned</span> : i.product_tag_id
                  ? <label className="flex justify-end gap-2"><input type="checkbox" checked={!!sel[i.id]} onChange={(e) => setSel({ ...sel, [i.id]: e.target.checked ? rem : '' })} />Return</label>
                  : <NumInput className="h-8" suffix="g" placeholder={`max ${rem}`} value={sel[i.id] ?? ''} onChange={(e) => setSel({ ...sel, [i.id]: e.target.value })} />}</td>
              </tr>
            );
          })}
        </tbody>
      </table>
      <div className="grid gap-3 sm:grid-cols-3">
        <Field label="Settle as"><Select value={settlement} onChange={(e) => setSettlement(e.target.value as typeof settlement)}>
          <option value="credit_note">Credit note (customer advance)</option><option value="refund">Refund money</option>{Number(sale.balance_due) > 0 && <option value="adjust_due">Reduce balance due</option>}</Select></Field>
        {settlement === 'refund' && <Field label="Refund by"><Select value={method} onChange={(e) => setMethod(e.target.value)}><option value="cash">Cash</option><option value="upi">UPI</option><option value="bank">Bank</option><option value="card">Card</option></Select></Field>}
        <Field label="Return value"><div className="num py-1.5 text-lg font-semibold">{pv.data ? money(pv.data.total) : '—'}</div></Field>
      </div>
      {pv.error && <div className="mt-2 text-sm text-red-600">{errMsg(pv.error)}</div>}
      <Field label="Reason" required className="mt-3"><Textarea value={reason} onChange={(e) => setReason(e.target.value)} /></Field>
      {approvalId && <div className="mt-3"><ApprovalChip a={appr.data} /></div>}
      {needsApproval && !approvalId && <p className="mt-2 text-xs text-amber-700">Refunds need manager approval for your role. Credit note does not.</p>}
    </Dialog>
  );
}
