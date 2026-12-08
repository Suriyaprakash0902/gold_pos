import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { ArrowLeft, Ban, HandCoins, Undo2 } from 'lucide-react';
import { useMemo, useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import { toast } from 'sonner';
import { PaymentPanel, type Tender } from '@/components/billing';
import { Button, Card, Dialog, Field, KV, NumInput, PageHeader, Skeleton, StatusBadge, Textarea } from '@/components/ui';
import { errMsg, get, newIdemKey, post } from '@/lib/api';
import { date, dateTime, grams, money } from '@/lib/format';
import { useCan } from '@/store/session';

type PI = Record<string, string> & { id: number; product: { name: string; stock_type: string }; purity: { label: string }; tag_number: string | null; product_tag_id: number | null };
type P = Record<string, string> & { id: number; status: string; items: PI[]; supplier: { id: number; name: string; gstin: string }; creator: { name: string }; returns: { id: number; return_number: string; total_amount: string; reason: string }[] };

export default function PurchaseDetail() {
  const { id } = useParams();
  const can = useCan();
  const qc = useQueryClient();
  const q = useQuery({ queryKey: ['purchase', id], queryFn: () => get<{ data: P }>(`/purchases/${id}`).then((r) => r.data) });
  const [pay, setPay] = useState(false);
  const [ret, setRet] = useState(false);
  const refresh = () => qc.invalidateQueries({ queryKey: ['purchase', id] });
  const cancel = useMutation({ mutationFn: () => post(`/purchases/${id}/cancel`), onSuccess: () => { toast.success('Cancelled'); refresh(); }, onError: (e) => toast.error(errMsg(e)) });
  const p = q.data;
  if (!p) return <div className="p-6"><Skeleton className="h-96" /></div>;
  return (
    <div className="mx-auto max-w-6xl p-4 lg:p-6">
      <PageHeader back={<Link to="/purchases" className="mb-1 inline-flex items-center gap-1 text-xs text-slate-500"><ArrowLeft className="size-3" />Purchases</Link>}
        title={<span className="flex items-center gap-2">{p.purchase_number ?? `Draft #${p.id}`}<StatusBadge status={p.status} /></span>}
        subtitle={`${p.supplier.name} · ${date(p.purchase_date)} · by ${p.creator?.name}`}
        actions={<>
          {p.status === 'finalized' && Number(p.balance_amount) > 0 && can('payments.supplier_pay') && <Button onClick={() => setPay(true)} icon={<HandCoins className="size-4" />}>Pay supplier</Button>}
          {p.status === 'finalized' && can('purchases.return') && <Button variant="outline" onClick={() => setRet(true)} icon={<Undo2 className="size-4" />}>Purchase return</Button>}
          {['draft', 'ordered'].includes(p.status) && can('purchases.update') && <Button variant="outline" className="text-red-600" loading={cancel.isPending} onClick={() => cancel.mutate()} icon={<Ban className="size-4" />}>Cancel</Button>}
        </>} />
      {p.status === 'pending_approval' && <div className="mb-4 rounded-lg bg-amber-50 px-4 py-3 text-sm text-amber-800">Waiting for approval. Stock will be added after a manager approves it in Approvals.</div>}
      <div className="grid gap-4 lg:grid-cols-3">
        <Card title="Items" className="lg:col-span-2" bodyClass="p-0">
          <table className="w-full text-sm">
            <thead className="bg-slate-50 text-xs uppercase text-slate-500"><tr>{['Item', 'Purity', 'Qty', 'Gross', 'Net', 'Fine', 'Rate', 'Taxable', 'Total', 'Cost'].map((h) => <th key={h} className="px-3 py-2 text-left">{h}</th>)}</tr></thead>
            <tbody className="divide-y divide-slate-100">{p.items.map((i) => (
              <tr key={i.id}><td className="px-3 py-2">{i.product?.name}{i.tag_number && <div className="text-xs text-slate-500">{i.tag_number}</div>}</td><td className="px-3">{i.purity?.label}</td><td className="num px-3">{Number(i.quantity)}</td>
                <td className="num px-3">{grams(i.gross_weight)}</td><td className="num px-3">{grams(i.net_weight)}</td><td className="num px-3">{grams(i.fine_weight)}</td><td className="num px-3">{money(i.rate)}</td>
                <td className="num px-3">{money(i.taxable_amount)}</td><td className="num px-3">{money(i.line_total)}</td><td className="num px-3">{money(i.cost_amount)}</td></tr>
            ))}</tbody>
          </table>
        </Card>
        <div className="space-y-4">
          <Card title="Totals"><KV cols={2} items={[['Supplier invoice', p.supplier_invoice_no ?? '—'], ['Taxable', money(p.taxable_amount)], ['CGST', money(p.cgst_amount)], ['SGST', money(p.sgst_amount)], ['IGST', money(p.igst_amount)],
            ['Other expenses', money(p.other_expenses)], ['Total', <b key="t">{money(p.total_amount)}</b>], ['Paid', money(p.paid_amount)], ['Returned', money(p.returned_amount)], ['Balance', <b key="b" className="text-amber-700">{money(p.balance_amount)}</b>]]} /></Card>
          {p.returns.length > 0 && <Card title="Returns">{p.returns.map((r) => <div key={r.id} className="flex justify-between text-sm"><span>{r.return_number}</span><span className="num">{money(r.total_amount)}</span></div>)}</Card>}
          {p.finalized_at && <div className="text-xs text-slate-500">Stock added {dateTime(p.finalized_at)}</div>}
        </div>
      </div>
      <PayDialog open={pay} p={p} onClose={() => setPay(false)} onDone={refresh} />
      <ReturnDialog open={ret} p={p} onClose={() => setRet(false)} onDone={refresh} />
    </div>
  );
}

function PayDialog({ open, p, onClose, onDone }: { open: boolean; p: P; onClose: () => void; onDone: () => void }) {
  const [t, setT] = useState<Tender[]>([]);
  const key = useMemo(() => newIdemKey(), [open]); // eslint-disable-line react-hooks/exhaustive-deps
  const m = useMutation({ mutationFn: () => post<{ message: string }>(`/purchases/${p.id}/pay`, { payments: t.map((x) => ({ method: x.method, amount: x.amount, reference_no: x.reference_no || undefined })) }, key),
    onSuccess: (r) => { toast.success(r.message); setT([]); onDone(); onClose(); }, onError: (e) => toast.error(errMsg(e)) });
  return (
    <Dialog open={open} onOpenChange={(o) => !o && onClose()} size="sm" title={`Pay ${p.supplier.name}`} description={`Balance ${money(p.balance_amount)}`}
      footer={<><Button variant="ghost" onClick={onClose}>Cancel</Button><Button disabled={!t.length} loading={m.isPending} onClick={() => m.mutate()}>Record payment</Button></>}>
      <PaymentPanel due={p.balance_amount} tenders={t} onChange={setT} />
    </Dialog>
  );
}

function ReturnDialog({ open, p, onClose, onDone }: { open: boolean; p: P; onClose: () => void; onDone: () => void }) {
  const [sel, setSel] = useState<Record<number, string>>({});
  const [reason, setReason] = useState('');
  const key = useMemo(() => newIdemKey(), [open]); // eslint-disable-line react-hooks/exhaustive-deps
  const items = Object.entries(sel).filter(([, w]) => Number(w) > 0).map(([i, w]) => ({ purchase_item_id: Number(i), net_weight: w }));
  const m = useMutation({ mutationFn: () => post<{ message: string }>(`/purchases/${p.id}/returns`, { reason, items }, key), onSuccess: (r) => { toast.success(r.message); setSel({}); onDone(); onClose(); }, onError: (e) => toast.error(errMsg(e)) });
  return (
    <Dialog open={open} onOpenChange={(o) => !o && onClose()} size="md" title="Purchase return" description="Stock goes out at its recorded cost; a debit note reduces the supplier balance."
      footer={<><Button variant="ghost" onClick={onClose}>Cancel</Button><Button disabled={!items.length || reason.length < 3} loading={m.isPending} onClick={() => m.mutate()}>Save return</Button></>}>
      <div className="space-y-2">
        {p.items.map((i) => {
          const rem = (Number(i.net_weight) - Number(i.returned_net_weight)).toFixed(3);
          return (
            <div key={i.id} className="flex items-center gap-3 text-sm">
              <span className="flex-1">{i.product?.name} {i.tag_number}</span><span className="num text-xs text-slate-500">{grams(rem)} left</span>
              {i.product_tag_id ? <input type="checkbox" disabled={Number(rem) <= 0} checked={!!sel[i.id]} onChange={(e) => setSel({ ...sel, [i.id]: e.target.checked ? rem : '' })} />
                : <div className="w-28"><NumInput className="h-8" disabled={Number(rem) <= 0} value={sel[i.id] ?? ''} onChange={(e) => setSel({ ...sel, [i.id]: e.target.value })} /></div>}
            </div>
          );
        })}
        <Field label="Reason" required><Textarea value={reason} onChange={(e) => setReason(e.target.value)} /></Field>
      </div>
    </Dialog>
  );
}
