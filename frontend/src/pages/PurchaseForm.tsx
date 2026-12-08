import { keepPreviousData, useMutation, useQuery } from '@tanstack/react-query';
import { ArrowLeft, Plus, Send, Trash2 } from 'lucide-react';
import { useMemo, useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { toast } from 'sonner';
import { SearchSelect, useDebounced } from '@/components/SearchSelect';
import { Badge, Button, Card, Field, Input, KV, NumInput, PageHeader, Select, Textarea } from '@/components/ui';
import { errMsg, newIdemKey, post } from '@/lib/api';
import { grams, money, today } from '@/lib/format';
import { useCan } from '@/store/session';
import { ProductDialog, type Product } from './Products';

type Sup = { id: number; name: string; gstin: string | null; balance: string };
type Line = { key: string; product: Product | null; tag_number: string; huid: string; quantity: string; gross_weight: string; stone_weight: string; rate_basis: 'purity' | 'fine'; rate: string; va_weight: string; making_amount: string; stone_charge: string };
const blank = (): Line => ({ key: newIdemKey(), product: null, tag_number: '', huid: '', quantity: '1', gross_weight: '', stone_weight: '0', rate_basis: 'purity', rate: '', va_weight: '0', making_amount: '0', stone_charge: '0' });

export default function PurchaseForm() {
  const nav = useNavigate();
  const can = useCan();
  const [supplier, setSupplier] = useState<Sup | null>(null);
  const [inv, setInv] = useState({ supplier_invoice_no: '', supplier_invoice_date: today(), purchase_date: today(), other_expenses: '0', notes: '' });
  const [lines, setLines] = useState<Line[]>([blank()]);
  const [newProd, setNewProd] = useState<string | null>(null);
  const key = useMemo(() => newIdemKey(), []);
  const items = lines.filter((l) => l.product && Number(l.gross_weight) > 0 && Number(l.rate) > 0).map((l) => ({
    product_id: l.product!.id, tag_number: l.product!.stock_type === 'tagged' ? l.tag_number || undefined : undefined, huid: l.huid || undefined,
    quantity: l.product!.stock_type === 'tagged' ? '1' : l.quantity, gross_weight: l.gross_weight, stone_weight: l.stone_weight || '0', rate_basis: l.rate_basis, rate: l.rate,
    va_weight: l.va_weight || '0', making_amount: l.making_amount || '0', stone_charge: l.stone_charge || '0',
  }));
  let n = 0;
  const lineIdx = lines.map((l) => (l.product && Number(l.gross_weight) > 0 && Number(l.rate) > 0 ? n++ : -1));
  const body = { supplier_id: supplier?.id, ...inv, supplier_invoice_no: inv.supplier_invoice_no || undefined, items };
  const dbody = useDebounced(JSON.stringify(body), 300);
  const pv = useQuery({ queryKey: ['pur-pv', dbody], queryFn: () => post<{ data: { totals: Record<string, string>; lines: Record<string, string>[] } }>('/purchases/preview', JSON.parse(dbody)).then((r) => r.data),
    enabled: !!supplier && items.length > 0, placeholderData: keepPreviousData, retry: false });
  const save = useMutation({
    mutationFn: (action: string) => post<{ data: { id: number }; message: string }>('/purchases', { ...body, action }, key),
    onSuccess: (r) => { toast.success(r.message); nav(`/purchases/${r.data.id}`); },
    onError: (e) => toast.error(errMsg(e), { duration: 6000 }),
  });
  const set = (k: string, p: Partial<Line>) => setLines(lines.map((l) => (l.key === k ? { ...l, ...p } : l)));
  const t = pv.data?.totals;
  return (
    <div className="mx-auto max-w-7xl p-4 lg:p-6">
      <PageHeader back={<Link to="/purchases" className="mb-1 inline-flex items-center gap-1 text-xs text-slate-500"><ArrowLeft className="size-3" />Purchases</Link>} title="New purchase" />
      <div className="grid gap-4 lg:grid-cols-[1fr_320px]">
        <div className="space-y-4">
          <Card title="Supplier & invoice">
            <div className="grid gap-3 sm:grid-cols-4">
              <Field label="Supplier" required className="sm:col-span-2"><SearchSelect<Sup> endpoint="/suppliers" value={supplier} onChange={setSupplier} render={(s) => <span>{s.name} <span className="text-xs text-slate-500">{s.gstin}</span></span>} /></Field>
              <Field label="Supplier invoice no." hint="Duplicates are blocked"><Input value={inv.supplier_invoice_no} onChange={(e) => setInv({ ...inv, supplier_invoice_no: e.target.value })} /></Field>
              <Field label="Invoice date"><Input type="date" value={inv.supplier_invoice_date} onChange={(e) => setInv({ ...inv, supplier_invoice_date: e.target.value })} /></Field>
            </div>
          </Card>
          <Card title="Items" actions={can('products.create') && <Button size="xs" variant="ghost" onClick={() => setNewProd('x')}>+ New product</Button>} bodyClass="p-2">
            <div className="space-y-2">
              {lines.map((l, i) => {
                const pl = pv.data?.lines?.[lineIdx[i]];
                const tagged = l.product?.stock_type === 'tagged';
                return (
                  <div key={l.key} className="grid grid-cols-2 items-end gap-2 rounded-md border border-slate-200 p-2 md:grid-cols-12">
                    <Field label={`#${i + 1} Product`} className="col-span-2 md:col-span-3"><SearchSelect<Product> endpoint="/products" value={l.product} onChange={(p) => set(l.key, { product: p })}
                      render={(p) => <span>{p.name} <Badge>{p.purity?.label}</Badge> <span className="text-xs text-slate-500">{p.stock_type}</span></span>} /></Field>
                    {tagged ? <Field label="Tag no." className="md:col-span-2"><Input value={l.tag_number} onChange={(e) => set(l.key, { tag_number: e.target.value })} invalid={!l.tag_number} /></Field>
                      : <Field label="Qty"><NumInput value={l.quantity} onChange={(e) => set(l.key, { quantity: e.target.value })} /></Field>}
                    {tagged ? <Field label="HUID"><Input maxLength={6} value={l.huid} onChange={(e) => set(l.key, { huid: e.target.value.toUpperCase() })} /></Field> : <div className="hidden md:block md:col-span-2" />}
                    <Field label="Gross g"><NumInput value={l.gross_weight} onChange={(e) => set(l.key, { gross_weight: e.target.value })} /></Field>
                    <Field label="Stone g"><NumInput value={l.stone_weight} onChange={(e) => set(l.key, { stone_weight: e.target.value })} /></Field>
                    <Field label="Rate basis"><Select value={l.rate_basis} onChange={(e) => set(l.key, { rate_basis: e.target.value as Line['rate_basis'] })}><option value="purity">Purity ₹/g</option><option value="fine">Fine ₹/g</option></Select></Field>
                    <Field label="Rate"><NumInput value={l.rate} onChange={(e) => set(l.key, { rate: e.target.value })} /></Field>
                    <Field label="Wastage g"><NumInput value={l.va_weight} onChange={(e) => set(l.key, { va_weight: e.target.value })} /></Field>
                    <Field label="Making ₹"><NumInput value={l.making_amount} onChange={(e) => set(l.key, { making_amount: e.target.value })} /></Field>
                    <div className="col-span-2 flex items-center justify-between gap-2 md:col-span-12">
                      <span className="num text-xs text-slate-600">{pl ? <>Net {grams(pl.net_weight)} · Fine {grams(pl.fine_weight)} · Taxable {money(pl.taxable_amount)} · GST {money(pl.tax_amount)} · <b>{money(pl.line_total)}</b></> : 'Enter product, weight and rate'}</span>
                      <Button size="xs" variant="ghost" className="text-red-600" onClick={() => setLines(lines.filter((x) => x.key !== l.key))} aria-label="Remove"><Trash2 className="size-3.5" /></Button>
                    </div>
                  </div>
                );
              })}
              <Button size="sm" variant="outline" icon={<Plus className="size-4" />} onClick={() => setLines([...lines, { ...blank(), product: lines[lines.length - 1]?.product ?? null, rate: lines[lines.length - 1]?.rate ?? '' }])}>Add line</Button>
            </div>
          </Card>
          <Card title="Other">
            <div className="grid gap-3 sm:grid-cols-3">
              <Field label="Freight / hallmarking ₹" hint="Added to item cost"><NumInput value={inv.other_expenses} onChange={(e) => setInv({ ...inv, other_expenses: e.target.value })} /></Field>
              <Field label="Purchase date"><Input type="date" value={inv.purchase_date} onChange={(e) => setInv({ ...inv, purchase_date: e.target.value })} /></Field>
              <Field label="Notes"><Textarea value={inv.notes} onChange={(e) => setInv({ ...inv, notes: e.target.value })} /></Field>
            </div>
          </Card>
        </div>
        <aside className="space-y-3 lg:sticky lg:top-4 lg:self-start">
          <Card title="Totals">
            <KV cols={2} items={[['Net weight', grams(t?.total_net_weight)], ['Fine weight', grams(t?.total_fine_weight)], ['Metal', money(t?.metal_value)], ['Making / VA / stone', money(t?.making_amount)],
              ['Other', money(t?.other_expenses)], ['Taxable', money(t?.taxable_amount)], ['GST', money(t?.tax_amount)], ['Round off', money(t?.round_off)], ['Total', <b key="t">{money(t?.total_amount)}</b>]]} />
            {pv.error && <div className="mt-2 text-sm text-red-600">{errMsg(pv.error)}</div>}
          </Card>
          <Button size="lg" className="w-full" disabled={!supplier || !items.length || !!pv.error} loading={save.isPending && save.variables === 'finalize'} onClick={() => save.mutate('finalize')} icon={<Send className="size-4" />}>
            {can('purchases.approve') ? 'Save & add to stock' : 'Send for approval'}</Button>
          <div className="grid grid-cols-2 gap-2">
            <Button variant="outline" disabled={!supplier || !items.length} onClick={() => save.mutate('order')}>Save as order</Button>
            <Button variant="ghost" disabled={!supplier || !items.length} onClick={() => save.mutate('draft')}>Save draft</Button>
          </div>
        </aside>
      </div>
      <ProductDialog product={newProd ? 'new' : null} onClose={() => setNewProd(null)} onSaved={(p) => setLines([...lines.filter((l) => l.product), { ...blank(), product: p }])} />
    </div>
  );
}
