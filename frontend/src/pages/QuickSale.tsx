import { useQuery } from '@tanstack/react-query';
import { PackagePlus, Printer, RefreshCcw, Save, Zap } from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { useApproval } from '@/components/approvals';
import {
  ApprovalGate, approvalsReady, CreditToggle, CustomerPicker, ExcessChoice, ExchangeEditor, exPayload, PaymentPanel, SaleSuccessDialog,
  TotalsPanel, useCheckout, usePreview, Warnings, type Customer, type ExItem, type SaleResult, type Tender,
} from '@/components/billing';
import { Badge, Button, Card, Field, Input, Kbd, NumInput, Segmented, Select, Toggle } from '@/components/ui';
import { get, type Paged } from '@/lib/api';
import { appUrl } from '@/lib/base';
import { cn, grams, money } from '@/lib/format';
import { purityRate, useHotkey, useMasters, useRates } from '@/lib/hooks';

type Pool = { id: number; name: string; sku: string; stock_type: string; purity_id: number; category_id: number; stock_net: string; stock_qty: string; va_type: string; va_value: string; making_type: string; making_value: string };
type TagRow = { id: number; tag_number: string; gross_weight: string; stone_weight: string; net_weight: string; product_id: number; product_name?: string };

const blank = { item_name: '', costRate: '', gross: '', stone: '0', vaMode: 'percent' as 'percent' | 'grams' | 'fixed' | 'none', vaPct: '', vaGrams: '', vaFixed: '', makingType: 'per_gram', making: '', stoneCharge: '', discType: 'none', disc: '', rate: '' };

export default function QuickSale() {
  const masters = useMasters();
  const rates = useRates();
  const weightRef = useRef<HTMLInputElement>(null);
  const [metalCode, setMetalCode] = useState<'gold' | 'silver'>('gold');
  const metal = masters.data?.metals.find((m) => m.code === metalCode);
  const purities = (masters.data?.purities ?? []).filter((p) => p.metal_id === metal?.id && p.is_active);
  const categories = (masters.data?.categories ?? []).filter((c) => c.metal_id === metal?.id && !c.parent_id && c.is_active);
  const [purityId, setPurityId] = useState<number | ''>('');
  const [categoryId, setCategoryId] = useState<number | ''>('');
  const [source, setSource] = useState<'pool' | 'tag' | 'new'>('pool');
  const [poolId, setPoolId] = useState<number | ''>('');
  const [tagCode, setTagCode] = useState('');
  const [tag, setTag] = useState<TagRow | null>(null);
  const [f, setF] = useState(blank);
  const [customer, setCustomer] = useState<Customer | null>(null);
  const [exOn, setExOn] = useState(false);
  const [exItems, setExItems] = useState<ExItem[]>([]);
  const [tenders, setTenders] = useState<Tender[]>([]);
  const [credit, setCredit] = useState(false);
  const [excess, setExcess] = useState<'' | 'payout' | 'advance'>('');
  const [apIds, setApIds] = useState<{ discount?: number; rate_override?: number }>({});
  const [done, setDone] = useState<SaleResult | null>(null);
  const [printAfter, setPrintAfter] = useState(false);

  // Metal change resets incompatible selections and picks the most common purity.
  useEffect(() => {
    const def = purities.find((p) => p.label === (metalCode === 'gold' ? '22K' : '925')) ?? purities[0];
    setPurityId(def?.id ?? ''); setCategoryId(''); setPoolId(''); setTag(null); setExItems([]);
  // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [metalCode, metal?.id]);

  const pools = useQuery({
    queryKey: ['qs-pools', purityId],
    queryFn: () => get<Paged<Pool>>('/products', { purity_id: purityId, stock_type: 'bulk', in_stock: 1, per_page: 50, status: 'active' }),
    enabled: !!purityId,
  });
  const poolList = (pools.data?.data ?? []).filter((p) => !categoryId || p.category_id === categoryId);
  useEffect(() => { if (source === 'pool' && poolList.length && !poolList.some((p) => p.id === poolId)) setPoolId(poolList[0].id); // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [pools.data, categoryId, source]);
  const pool = poolList.find((p) => p.id === poolId);

  const rate = purityRate(rates.data, purityId || null);
  const buyRate = (rates.data ?? []).find((r) => r.purity_id === purityId)?.buy?.rate_per_gram;
  const net = Math.max(Number(f.gross || 0) - Number(f.stone || 0), 0);
  const netStr = tag ? tag.net_weight : net.toFixed(3);

  // VA % ⇄ grams stay in sync (one charge, two views).
  const setVaPct = (v: string) => setF({ ...f, vaMode: 'percent', vaPct: v, vaGrams: Number(netStr) ? ((Number(netStr) * Number(v || 0)) / 100).toFixed(3) : '' });
  const setVaGrams = (v: string) => setF({ ...f, vaMode: 'grams', vaGrams: v, vaPct: Number(netStr) ? ((Number(v || 0) / Number(netStr)) * 100).toFixed(2) : '' });

  const item = useMemo(() => {
    if (source === 'tag' && !tag) return null;
    if (source === 'pool' && (!pool || !(Number(f.gross) > 0))) return null;
    if (source === 'new' && (!purityId || !categoryId || !f.item_name.trim() || !(Number(f.gross) > 0))) return null;
    const va = f.vaMode === 'percent' ? { va_type: 'percent', va_value: f.vaPct || '0' } : f.vaMode === 'grams' ? { va_type: 'grams', va_value: f.vaGrams || '0' } : f.vaMode === 'fixed' ? { va_type: 'fixed', va_value: f.vaFixed || '0' } : { va_type: 'none', va_value: '0' };
    return {
      ...(source === 'tag' ? { product_tag_id: tag!.id }
        : source === 'new' ? { new_product: true, purity_id: purityId, category_id: categoryId, cost_rate: f.costRate || undefined, gross_weight: f.gross, stone_weight: f.stone || '0', quantity: '1' }
        : { product_id: pool!.id, gross_weight: f.gross, stone_weight: f.stone || '0', quantity: '1' }),
      item_name: f.item_name || undefined, rate: f.rate || undefined, ...va,
      making_type: f.makingType, making_value: f.making || '0', stone_charge: f.stoneCharge || '0',
      discount_type: f.discType, discount_value: f.discType === 'none' ? '0' : f.disc || '0', discount_on: 'total',
    };
  }, [source, tag, pool, f, purityId, categoryId]);
  const base = useMemo(() => item ? { sale_type: 'quick', customer_id: customer?.id, items: [item], exchange_items: exOn ? exPayload(exItems) : [] } : null, [item, customer, exOn, exItems]);
  const preview = usePreview(base);
  const p = preview.data;
  const due = Number(p?.totals.net_payable ?? 0) > 0 ? p!.totals.net_payable : '0';
  const paid = tenders.reduce((s, t) => s + Number(t.amount || 0), 0);
  const balance = (Number(due) - paid).toFixed(2);
  const isExcess = Number(p?.totals.excess_credit ?? 0) > 0;
  const dAp = useApproval(apIds.discount).data;
  const rAp = useApproval(apIds.rate_override).data;
  const ready = !!p && !!item && !preview.isError && !preview.isFetching && approvalsReady(p, apIds, dAp, rAp)
    && (isExcess ? !!excess : Number(balance) === 0 || (credit && Number(balance) > 0)) && Number(balance) >= 0;

  const reset = () => {
    setF(blank); setTag(null); setTagCode(''); setCustomer(null); setExOn(false); setExItems([]); setTenders([]); setCredit(false); setExcess(''); setApIds({}); setDone(null);
    setTimeout(() => weightRef.current?.focus(), 50);
  };
  const checkout = useCheckout('/sales/quick', (s) => {
    setDone(s);
    if (printAfter) window.open(appUrl(`/sales/${s.id}/print?format=thermal&auto=1`), '_blank', 'noopener');
  });
  const save = (print: boolean) => {
    if (!ready || checkout.isPending) return;
    setPrintAfter(print);
    checkout.mutate({ ...base!, payments: tenders.filter((t) => Number(t.amount) > 0).map((t) => ({ method: t.method, amount: t.amount, reference_no: t.reference_no || undefined })),
      allow_credit: credit, excess_settlement: excess || undefined, approvals: apIds });
  };
  useHotkey('f9', (e) => { e.preventDefault(); save(false); }, [ready, base, tenders, credit, excess, apIds]);
  useHotkey('f10', (e) => { e.preventDefault(); save(true); }, [ready, base, tenders, credit, excess, apIds]);
  useEffect(() => { if (tenders.length === 1 && tenders[0].method === 'cash') setTenders([{ ...tenders[0], amount: due }]); // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [due]);

  const findTag = async () => {
    if (!tagCode.trim()) return;
    try {
      const r = await get<{ data: { type: string; tag?: TagRow; product: { name: string; purity_id: number } } }>('/products/lookup', { code: tagCode.trim() });
      if (r.data.type !== 'tag' || !r.data.tag) throw new Error('Scan a tag number for tagged items.');
      setTag({ ...r.data.tag, product_name: r.data.product.name });
      setPurityId(r.data.product.purity_id);
    } catch (e) { setTag(null); (await import('sonner')).toast.error((e as Error).message); }
  };

  const enterNext = (e: React.KeyboardEvent<HTMLDivElement>) => {
    if (e.key !== 'Enter' || (e.target as HTMLElement).tagName === 'BUTTON' || (e.target as HTMLElement).tagName === 'TEXTAREA') return;
    e.preventDefault();
    const els = Array.from(e.currentTarget.querySelectorAll<HTMLElement>('input:not([disabled]),select:not([disabled])'));
    const i = els.indexOf(e.target as HTMLElement);
    els[i + 1]?.focus();
  };

  return (
    <div className="mx-auto grid max-w-7xl gap-4 p-4 lg:grid-cols-[1fr_380px]" onKeyDown={enterNext}>
      <div className="space-y-4">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <h1 className="flex items-center gap-2 text-xl font-semibold"><Zap className="size-5 text-gold-500" />Quick Sale</h1>
          <Segmented size="lg" value={metalCode} onChange={setMetalCode} options={[
            { value: 'gold', label: 'Gold', className: 'text-gold-700' }, { value: 'silver', label: 'Silver', className: 'text-silver-600' }]} />
        </div>

        <Card title="Item">
          <div className="grid gap-3 sm:grid-cols-4">
            <Field label="Purity" required>
              <Select value={purityId} onChange={(e) => setPurityId(Number(e.target.value) || '')}>
                {purities.map((pp) => <option key={pp.id} value={pp.id}>{pp.label}{pp.karat ? '' : ''} ({Number(pp.fineness)})</option>)}
              </Select>
            </Field>
            <Field label="Today's rate / g" hint={rate ? (rate.is_current ? `${rate.source === 'derived' ? 'Derived · ' : ''}${rate.scope}` : 'Not updated today!') : 'No rate set'}>
              <NumInput value={f.rate} placeholder={rate?.rate_per_gram ? Number(rate.rate_per_gram).toFixed(2) : '—'} onChange={(e) => setF({ ...f, rate: e.target.value })}
                className={cn(f.rate && 'bg-amber-50', rate && !rate.is_current && 'border-red-400')} />
            </Field>
            <Field label="Category" required={source === 'new'}><Select value={categoryId} onChange={(e) => setCategoryId(Number(e.target.value) || '')} placeholder="All">{categories.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}</Select></Field>
            <Field label="Item name" required={source === 'new'} hint={source === 'new' ? 'Saved as a new product' : 'Printed on the bill'}><Input value={f.item_name} onChange={(e) => setF({ ...f, item_name: e.target.value })} placeholder={pool?.name ?? tag?.product_name ?? 'e.g. Ladies ring'} /></Field>
          </div>

          <div className="mt-4 flex items-center gap-3">
            <span className="text-xs font-medium uppercase text-slate-500">Stock from</span>
            <Segmented size="sm" value={source} onChange={(v) => { setSource(v); setTag(null); }} options={[{ value: 'pool', label: 'Bulk stock (weight)' }, { value: 'tag', label: 'Tagged item' }, { value: 'new', label: 'New item (no stock)' }]} />
          </div>
          {source === 'new' ? (
            <div className="mt-3 space-y-3">
              <div className="grid gap-3 sm:grid-cols-4">
                <Field label="Gross weight" required><NumInput ref={weightRef} autoFocus suffix="g" value={f.gross} onChange={(e) => setF({ ...f, gross: e.target.value })} /></Field>
                <Field label="Stone weight"><NumInput suffix="g" value={f.stone} onChange={(e) => setF({ ...f, stone: e.target.value })} /></Field>
                <Field label="Cost rate / g" hint="For profit report" className="sm:col-span-2">
                  <NumInput value={f.costRate} placeholder={buyRate ? `Today's buying ` : 'Buying rate'} onChange={(e) => setF({ ...f, costRate: e.target.value })} />
                </Field>
              </div>
              <div className="flex items-start gap-2 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
                <PackagePlus className="mt-0.5 size-4 shrink-0" />
                <span>Not in stock. On save, <b>{f.item_name.trim() || 'this item'}</b> is added as a product (or the existing one with the same name is used), its weight is brought in as opening stock and sold on this bill, so stock, sales, profit and GST reports all include it.</span>
              </div>
            </div>
          ) : source === 'pool' ? (
            <div className="mt-3 grid gap-3 sm:grid-cols-4">
              <Field label="Stock pool" className="sm:col-span-2" error={pools.isFetched && !poolList.length ? 'No bulk stock for this purity at this location' : undefined}>
                <Select value={poolId} onChange={(e) => setPoolId(Number(e.target.value) || '')}>{poolList.map((pp) => <option key={pp.id} value={pp.id}>{pp.name} — {grams(pp.stock_net)} available</option>)}</Select>
              </Field>
              <Field label="Gross weight" required><NumInput ref={weightRef} autoFocus suffix="g" value={f.gross} onChange={(e) => setF({ ...f, gross: e.target.value })} invalid={!!pool && Number(f.gross) > Number(pool.stock_net)} /></Field>
              <Field label="Stone weight"><NumInput suffix="g" value={f.stone} onChange={(e) => setF({ ...f, stone: e.target.value })} /></Field>
            </div>
          ) : (
            <div className="mt-3 grid gap-3 sm:grid-cols-4">
              <Field label="Tag / barcode" className="sm:col-span-2"><div className="flex gap-2"><Input value={tagCode} onChange={(e) => setTagCode(e.target.value)} onKeyDown={(e) => { if (e.key === 'Enter') { e.stopPropagation(); e.preventDefault(); findTag(); } }} placeholder="Scan tag" /><Button variant="outline" onClick={findTag}>Find</Button></div></Field>
              {tag && <div className="sm:col-span-2 rounded-md bg-emerald-50 p-2 text-sm"><b>{tag.product_name}</b> · Tag {tag.tag_number}<br /><span className="num">Gross {grams(tag.gross_weight)} · Net {grams(tag.net_weight)}</span></div>}
            </div>
          )}
          <div className="mt-3 flex gap-6 rounded-lg bg-slate-50 px-3 py-2 text-sm">
            <span>Net weight <b className="num">{grams(netStr)}</b></span>
            {p?.lines?.[0] && <><span>Fine <b className="num">{grams(p.lines[0].fine_weight)}</b></span><span>Metal value <b className="num">{money(p.lines[0].metal_value)}</b></span></>}
          </div>
        </Card>

        <Card title="Charges & discount">
          <div className="grid gap-3 sm:grid-cols-4">
            <Field label="VA / wastage">
              <Select value={f.vaMode} onChange={(e) => setF({ ...f, vaMode: e.target.value as typeof f.vaMode })}><option value="percent">Percent / grams</option><option value="fixed">Fixed amount</option><option value="none">No VA</option></Select>
            </Field>
            {f.vaMode === 'fixed' ? (
              <Field label="VA amount ₹"><NumInput value={f.vaFixed} onChange={(e) => setF({ ...f, vaFixed: e.target.value })} /></Field>
            ) : f.vaMode !== 'none' ? (
              <>
                <Field label="VA %"><NumInput suffix="%" value={f.vaPct} onChange={(e) => setVaPct(e.target.value)} /></Field>
                <Field label="VA grams" hint={p?.lines?.[0] ? money(p.lines[0].va_amount) : undefined}><NumInput suffix="g" value={f.vaGrams} onChange={(e) => setVaGrams(e.target.value)} /></Field>
              </>
            ) : <div className="sm:col-span-2" />}
            <Field label="Stone charges ₹"><NumInput value={f.stoneCharge} onChange={(e) => setF({ ...f, stoneCharge: e.target.value })} /></Field>
            <Field label="Making type"><Select value={f.makingType} onChange={(e) => setF({ ...f, makingType: e.target.value })}><option value="per_gram">₹ per gram</option><option value="fixed">Fixed ₹</option><option value="percent_metal">% of metal</option><option value="percent_metal_va">% of metal + VA</option><option value="none">None</option></Select></Field>
            <Field label="Making value" hint={p?.lines?.[0] ? money(p.lines[0].making_amount) : undefined}><NumInput value={f.making} onChange={(e) => setF({ ...f, making: e.target.value })} disabled={f.makingType === 'none'} /></Field>
            <Field label="Discount"><Select value={f.discType} onChange={(e) => setF({ ...f, discType: e.target.value })}><option value="none">None</option><option value="percent">Percent</option><option value="fixed">Amount ₹</option></Select></Field>
            <Field label="Discount value" hint={p?.lines?.[0] && Number(p.lines[0].discount_amount) > 0 ? `−${money(p.lines[0].discount_amount)}` : undefined}><NumInput value={f.disc} disabled={f.discType === 'none'} onChange={(e) => setF({ ...f, disc: e.target.value })} /></Field>
          </div>
        </Card>

        <Card title={<span className="flex items-center gap-2"><RefreshCcw className="size-4 text-gold-600" />Old gold / silver exchange</span>} actions={<Toggle checked={exOn} onChange={setExOn} label="Exchange" />}>
          {exOn ? <ExchangeEditor items={exItems} onChange={setExItems} preview={p?.exchange_items} defaultMetalId={metal?.id} /> : <p className="text-sm text-slate-500">Turn on to deduct old jewellery from this bill.</p>}
        </Card>
      </div>

      <aside className="space-y-4 lg:sticky lg:top-4 lg:self-start">
        <Card title="Customer"><CustomerPicker value={customer} onChange={setCustomer} /></Card>
        <Card title={<span className="flex items-center gap-2">Summary {preview.isFetching && <Badge>updating…</Badge>}</span>}>
          <TotalsPanel p={p} loading={preview.isFetching} />
        </Card>
        <Warnings list={p?.warnings} error={preview.error} />
        <ApprovalGate preview={p} ids={apIds} setIds={setApIds} />
        {isExcess ? <ExcessChoice excess={p!.totals.excess_credit} value={excess} onChange={setExcess} customer={customer} /> : (
          <Card title="Payment"><PaymentPanel due={due} tenders={tenders} onChange={setTenders} /></Card>
        )}
        <CreditToggle value={credit} onChange={setCredit} customer={customer} balance={balance} />
        <div className="card p-4">
          <div className="mb-3 flex items-end justify-between"><span className="text-sm text-slate-600">{isExcess ? 'Payable to customer' : 'Net payable'}</span><span className="num text-3xl font-bold text-emerald-800">{money(isExcess ? p?.totals.excess_credit : due)}</span></div>
          <div className="grid grid-cols-2 gap-2">
            <Button size="lg" variant="outline" disabled={!ready} loading={checkout.isPending && !printAfter} onClick={() => save(false)} icon={<Save className="size-4" />}>Save <Kbd>F9</Kbd></Button>
            <Button size="lg" disabled={!ready} loading={checkout.isPending && printAfter} onClick={() => save(true)} icon={<Printer className="size-4" />}>Save & Print <Kbd>F10</Kbd></Button>
          </div>
        </div>
      </aside>
      <SaleSuccessDialog sale={done} onNew={reset} />
    </div>
  );
}
