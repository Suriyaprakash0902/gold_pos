import { useMutation, useQuery } from '@tanstack/react-query';
import { ChevronDown, ChevronUp, FileText, PauseCircle, PiggyBank, RefreshCcw, ScanBarcode, ShoppingCart, Trash2, Wallet } from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { useNavigate, useSearchParams } from 'react-router-dom';
import { toast } from 'sonner';
import { useApproval } from '@/components/approvals';
import {
  ApprovalGate, approvalsReady, CreditToggle, CustomerPicker, ExcessChoice, ExchangeEditor, exPayload, PaymentPanel, SaleSuccessDialog,
  TotalsPanel, useCheckout, usePreview, Warnings, type Customer, type ExItem, type SaleResult, type Tender,
} from '@/components/billing';
import { SearchSelect } from '@/components/SearchSelect';
import { Badge, Button, Dialog, Empty, Field, Kbd, NumInput, Select } from '@/components/ui';
import { errMsg, get, post, type Paged } from '@/lib/api';
import { cn, grams, money } from '@/lib/format';
import { useHotkey } from '@/lib/hooks';
import { useCan } from '@/store/session';
import type { Member } from './Chits';

type Ov = Partial<Record<'rate' | 'va_type' | 'va_value' | 'making_type' | 'making_value' | 'stone_charge' | 'discount_type' | 'discount_value' | 'discount_on', string>>;
type Line = { key: string; product_tag_id?: number; product_id?: number; item_name: string; tag_number?: string; gross_weight?: string; stone_weight?: string; quantity?: string; ov: Ov };
type ProductRow = { id: number; name: string; sku: string; stock_type: 'tagged' | 'bulk'; purity?: { label: string }; metal?: { code: string }; stock_net?: string; stock_qty?: string };
type TagRow = { id: number; tag_number: string; gross_weight: string; net_weight: string; huid: string | null; product_name?: string };

let seq = 0;
const k = () => `l${++seq}`;

export default function Pos() {
  const can = useCan();
  const nav = useNavigate();
  const [sp, setSp] = useSearchParams();
  const scanRef = useRef<HTMLInputElement>(null);
  const [scan, setScan] = useState('');
  const [lines, setLines] = useState<Line[]>([]);
  const [open, setOpen] = useState<string | null>(null);
  const [customer, setCustomer] = useState<Customer | null>(null);
  const [exItems, setExItems] = useState<ExItem[]>([]);
  const [exIds, setExIds] = useState<number[]>([]);
  const [showEx, setShowEx] = useState(false);
  const [chitIds, setChitIds] = useState<number[]>([]);
  const [advance, setAdvance] = useState('');
  const [tenders, setTenders] = useState<Tender[]>([]);
  const [credit, setCredit] = useState(false);
  const [excess, setExcess] = useState<'' | 'payout' | 'advance'>('');
  const [apIds, setApIds] = useState<{ discount?: number; rate_override?: number }>({});
  const [fromSale, setFromSale] = useState<number | null>(null);
  const [pickTags, setPickTags] = useState<ProductRow | null>(null);
  const [done, setDone] = useState<SaleResult | null>(null);
  const [showHeld, setShowHeld] = useState(false);

  const items = useMemo(() => lines.map((l) => ({
    product_tag_id: l.product_tag_id, product_id: l.product_tag_id ? undefined : l.product_id, item_name: l.item_name,
    gross_weight: l.product_tag_id ? undefined : l.gross_weight || '0', stone_weight: l.product_tag_id ? undefined : l.stone_weight || '0',
    quantity: l.product_tag_id ? undefined : l.quantity || '1', ...Object.fromEntries(Object.entries(l.ov).filter(([, v]) => v !== '' && v !== undefined)),
  })), [lines]);
  const base = useMemo(() => ({
    sale_type: 'standard', customer_id: customer?.id, items, exchange_items: exPayload(exItems), exchange_ids: exIds.length ? exIds : undefined,
    chit_ids: chitIds.length ? chitIds : undefined, advance_applied: advance || undefined,
  }), [customer, items, exItems, exIds, chitIds, advance]);
  const approvedEx = useQuery({
    queryKey: ['approved-ex', customer?.id],
    queryFn: () => get<Paged<{ id: number; exchange_number: string; available_credit: string }>>('/exchanges', { customer_id: customer!.id, available: 1, from: '2000-01-01', per_page: 20 }),
    enabled: !!customer && !customer.is_walk_in,
  });
  const custChits = useQuery({
    queryKey: ['pos-chits', customer?.id],
    queryFn: () => get<Paged<Member>>('/chits', { customer_id: customer!.id, status: 'active,matured', per_page: 20 }),
    enabled: !!customer && !customer.is_walk_in,
  });
  const chits = custChits.data?.data ?? [];
  const approvedCredits = (approvedEx.data?.data ?? []).filter((e) => Number(e.available_credit) > 0);
  useEffect(() => { setExIds([]); setChitIds([]); }, [customer?.id]);
  const preview = usePreview(lines.length ? base : null);
  const p = preview.data;
  const net = p?.totals.net_payable ?? '0';
  const due = Number(net) > 0 ? net : '0';
  const paid = tenders.reduce((s, t) => s + Number(t.amount || 0), 0);
  const balance = (Number(due) - paid).toFixed(2);
  const dAp = useApproval(apIds.discount).data;
  const rAp = useApproval(apIds.rate_override).data;

  const reset = () => {
    setLines([]); setCustomer(null); setExItems([]); setExIds([]); setChitIds([]); setShowEx(false); setAdvance(''); setTenders([]); setCredit(false); setExcess(''); setApIds({}); setFromSale(null); setDone(null);
    setTimeout(() => scanRef.current?.focus(), 50);
  };
  const checkout = useCheckout('/sales', (s) => setDone(s));

  // Resume a held bill / quotation
  useEffect(() => {
    const id = sp.get('resume');
    if (!id) return;
    get<{ data: { from_sale_id: number; input: { customer_id?: number; items: Line[] } } }>(`/sales/${id}/resume`).then(async (r) => {
      const inp = r.data.input;
      setFromSale(r.data.from_sale_id);
      setLines((inp.items ?? []).map((i: Record<string, unknown>) => ({ key: k(), product_tag_id: i.product_tag_id as number, product_id: i.product_id as number, item_name: (i.item_name as string) || 'Item', gross_weight: i.gross_weight as string, stone_weight: i.stone_weight as string, quantity: i.quantity as string, ov: {} })));
      if (inp.customer_id) setCustomer((await get<{ data: Customer }>(`/customers/${inp.customer_id}`)).data);
      toast.success('Bill resumed');
      sp.delete('resume'); setSp(sp, { replace: true });
    }).catch((e) => toast.error(errMsg(e)));
  // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  const addTag = (t: TagRow, name?: string) => {
    if (lines.some((l) => l.product_tag_id === t.id)) { toast.warning(`Tag ${t.tag_number} is already in the bill`); return; }
    setLines((ls) => [...ls, { key: k(), product_tag_id: t.id, item_name: name ?? t.product_name ?? 'Item', tag_number: t.tag_number, ov: {} }]);
  };
  const addBulk = (pr: ProductRow) => {
    const key = k();
    setLines((ls) => [...ls, { key, product_id: pr.id, item_name: pr.name, gross_weight: '', stone_weight: '0', quantity: '1', ov: {} }]);
    setOpen(key);
    setTimeout(() => document.getElementById(`w-${key}`)?.focus(), 60);
  };
  const onScan = async () => {
    const code = scan.trim();
    if (!code) return;
    try {
      const r = await get<{ data: { type: string; tag?: TagRow; product: ProductRow } }>('/products/lookup', { code });
      if (r.data.type === 'tag' && r.data.tag) addTag(r.data.tag, r.data.product.name);
      else if (r.data.type === 'tagged_product') setPickTags(r.data.product);
      else addBulk(r.data.product);
      setScan('');
    } catch (e) { toast.error(errMsg(e)); scanRef.current?.select(); }
  };
  const setLine = (key: string, patch: Partial<Line>) => setLines((ls) => ls.map((l) => (l.key === key ? { ...l, ...patch } : l)));
  const setOv = (key: string, patch: Ov) => setLines((ls) => ls.map((l) => (l.key === key ? { ...l, ov: { ...l.ov, ...patch } } : l)));

  const body = () => ({
    ...base, from_sale_id: fromSale ?? undefined,
    payments: tenders.filter((t) => Number(t.amount) > 0).map((t) => ({ method: t.method, amount: t.amount, reference_no: t.reference_no || undefined })),
    allow_credit: credit, excess_settlement: excess || undefined,
    approvals: { discount: apIds.discount, rate_override: apIds.rate_override },
  });
  const isExcess = Number(p?.totals.excess_credit ?? 0) > 0;
  const ready = !!p && !preview.isError && !preview.isFetching && approvalsReady(p, apIds, dAp, rAp)
    && (isExcess ? !!excess : Number(balance) === 0 || (credit && Number(balance) > 0)) && Number(balance) >= 0;
  const doCheckout = () => { if (ready && !checkout.isPending) checkout.mutate(body()); };

  const hold = useMutation({
    mutationFn: (kind: 'hold' | 'quotation') => post<{ data: { id: number } }>(`/sales/${kind}`, { ...base, from_sale_id: fromSale ?? undefined }),
    onSuccess: (_r, kind) => { toast.success(kind === 'hold' ? 'Bill held – resume it from Held bills' : 'Quotation saved'); reset(); },
    onError: (e) => toast.error(errMsg(e)),
  });

  useHotkey('f2', (e) => { e.preventDefault(); scanRef.current?.focus(); });
  useHotkey('f9', (e) => { e.preventDefault(); doCheckout(); }, [ready, base, tenders, credit, excess, apIds]);
  useHotkey('mod+enter', (e) => { e.preventDefault(); doCheckout(); }, [ready, base, tenders, credit, excess, apIds]);
  useHotkey('f8', (e) => { e.preventDefault(); if (lines.length) hold.mutate('hold'); }, [lines, base]);
  useEffect(() => { scanRef.current?.focus(); }, []);
  // keep a single tender in sync with the amount due
  useEffect(() => { if (tenders.length === 1 && !tenders[0].reference_no && tenders[0].method === 'cash') setTenders([{ ...tenders[0], amount: due }]); // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [due]);

  return (
    <div className="grid h-full grid-cols-1 gap-0 xl:grid-cols-[1fr_400px]">
      {/* ------------------------------------------------ LEFT: products & cart */}
      <div className="flex min-h-0 flex-col border-r border-slate-200">
        <div className="flex flex-wrap items-center gap-2 border-b border-slate-200 bg-white px-4 py-3">
          <div className="relative min-w-64 flex-1">
            <ScanBarcode className="pointer-events-none absolute left-3 top-1/2 size-5 -translate-y-1/2 text-slate-400" />
            <input ref={scanRef} value={scan} onChange={(e) => setScan(e.target.value)} onKeyDown={(e) => e.key === 'Enter' && onScan()}
              placeholder="Scan barcode / tag / HUID and press Enter" aria-label="Scan"
              className="h-11 w-full rounded-lg border-2 border-emerald-600/40 bg-white pl-10 pr-14 text-base outline-none focus:border-emerald-600" />
            <span className="absolute right-3 top-1/2 -translate-y-1/2"><Kbd>F2</Kbd></span>
          </div>
          <div className="w-72">
            <SearchSelect<ProductRow> endpoint="/products" params={{ in_stock: 1, status: 'active' }} value={null} placeholder="Search product by name…" clearable={false}
              onChange={(pr) => pr && (pr.stock_type === 'tagged' ? setPickTags(pr) : addBulk(pr))}
              render={(pr) => <div className="flex justify-between gap-2"><span>{pr.name} <Badge tone={pr.metal?.code === 'silver' ? 'silver' : 'gold'}>{pr.purity?.label}</Badge></span><span className="num text-xs text-slate-500">{pr.stock_type === 'tagged' ? `${Number(pr.stock_qty)} pcs` : grams(pr.stock_net)}</span></div>} />
          </div>
          <Button variant="outline" onClick={() => setShowHeld(true)} icon={<PauseCircle className="size-4" />}>Held bills</Button>
        </div>

        <div className="min-h-0 flex-1 overflow-y-auto bg-slate-50/50 p-4">
          {lines.length === 0 ? (
            <Empty icon={<ShoppingCart className="size-6" />} title="Scan an item to start the bill" hint={<>Tagged jewellery adds instantly. Bulk items ask for weight. Shortcuts: <Kbd>F2</Kbd> scan · <Kbd>F8</Kbd> hold · <Kbd>F9</Kbd> checkout</>} />
          ) : (
            <div className="space-y-2">
              {lines.map((l, i) => {
                const pl = p?.lines?.[i];
                const isOpen = open === l.key;
                return (
                  <div key={l.key} className="card overflow-hidden">
                    <div className="flex flex-wrap items-center gap-3 px-3 py-2.5">
                      <div className="w-6 text-center text-xs font-semibold text-slate-400">{i + 1}</div>
                      <div className="min-w-40 flex-1">
                        <div className="font-medium text-slate-900">{l.item_name}</div>
                        <div className="flex flex-wrap gap-x-3 text-xs text-slate-500">
                          {l.tag_number && <span>Tag {l.tag_number}</span>}
                          {pl && <><span>{pl.purity_label}</span><span>Gross {grams(pl.gross_weight)}</span><span>Net <b className="text-slate-700">{grams(pl.net_weight)}</b></span>
                            <span className={cn(pl.rate_overridden && 'font-semibold text-amber-700')}>@ {money(pl.rate)}/g{pl.rate_source === 'derived' && ' (derived)'}</span></>}
                        </div>
                      </div>
                      {!l.product_tag_id && (
                        <div className="flex items-center gap-1.5">
                          <div className="w-24"><NumInput id={`w-${l.key}`} className="h-8" suffix="g" placeholder="Gross" value={l.gross_weight} onChange={(e) => setLine(l.key, { gross_weight: e.target.value })} aria-label="Gross weight" /></div>
                          <div className="w-20"><NumInput className="h-8" suffix="g" placeholder="Stone" value={l.stone_weight} onChange={(e) => setLine(l.key, { stone_weight: e.target.value })} aria-label="Stone weight" /></div>
                        </div>
                      )}
                      <div className="w-28 text-right">
                        <div className="num font-semibold text-slate-900">{pl ? money(pl.line_total) : '—'}</div>
                        {pl && Number(pl.discount_amount) > 0 && <div className="num text-xs text-red-600">−{money(pl.discount_amount)}</div>}
                      </div>
                      <button className="rounded p-1.5 text-slate-500 hover:bg-slate-100" onClick={() => setOpen(isOpen ? null : l.key)} aria-label="Edit charges">{isOpen ? <ChevronUp className="size-4" /> : <ChevronDown className="size-4" />}</button>
                      <button className="rounded p-1.5 text-slate-400 hover:bg-red-50 hover:text-red-600" onClick={() => setLines(lines.filter((x) => x.key !== l.key))} aria-label="Remove line"><Trash2 className="size-4" /></button>
                    </div>
                    {isOpen && (
                      <div className="grid grid-cols-2 gap-2 border-t border-slate-100 bg-slate-50 px-3 py-3 sm:grid-cols-4 lg:grid-cols-8">
                        <Field label="Rate / g" hint={pl ? `Today ${money(pl.system_rate)}` : undefined}>
                          <NumInput className="h-8" disabled={!can('sales.override_rate', 'sales.create')} placeholder={pl?.system_rate} value={l.ov.rate ?? ''} onChange={(e) => setOv(l.key, { rate: e.target.value })} />
                        </Field>
                        <Field label="VA type"><Select className="h-8" value={l.ov.va_type ?? pl?.va_type ?? 'percent'} onChange={(e) => setOv(l.key, { va_type: e.target.value })}>
                          <option value="percent">VA %</option><option value="grams">VA grams</option><option value="fixed">Fixed ₹</option><option value="none">None</option></Select></Field>
                        <Field label="VA value" hint={pl ? `${grams(pl.va_weight)} = ${money(pl.va_amount)}` : undefined}><NumInput className="h-8" placeholder={pl?.va_value} value={l.ov.va_value ?? ''} onChange={(e) => setOv(l.key, { va_value: e.target.value })} /></Field>
                        <Field label="Making type"><Select className="h-8" value={l.ov.making_type ?? pl?.making_type ?? 'per_gram'} onChange={(e) => setOv(l.key, { making_type: e.target.value })}>
                          <option value="per_gram">₹ / gram</option><option value="fixed">Fixed / piece</option><option value="percent_metal">% of metal</option><option value="percent_metal_va">% of metal+VA</option><option value="none">None</option></Select></Field>
                        <Field label="Making value" hint={pl ? money(pl.making_amount) : undefined}><NumInput className="h-8" placeholder={pl?.making_value} value={l.ov.making_value ?? ''} onChange={(e) => setOv(l.key, { making_value: e.target.value })} /></Field>
                        <Field label="Stone ₹"><NumInput className="h-8" placeholder={pl?.stone_charge} value={l.ov.stone_charge ?? ''} onChange={(e) => setOv(l.key, { stone_charge: e.target.value })} /></Field>
                        <Field label="Discount"><Select className="h-8" value={l.ov.discount_type ?? 'none'} onChange={(e) => setOv(l.key, { discount_type: e.target.value })}>
                          <option value="none">None</option><option value="percent">%</option><option value="fixed">₹</option></Select></Field>
                        <Field label="Disc. on">
                          <div className="flex gap-1">
                            <NumInput className="h-8" disabled={(l.ov.discount_type ?? 'none') === 'none'} value={l.ov.discount_value ?? ''} onChange={(e) => setOv(l.key, { discount_value: e.target.value })} />
                            <Select className="h-8 w-24" value={l.ov.discount_on ?? 'total'} onChange={(e) => setOv(l.key, { discount_on: e.target.value })}><option value="total">Total</option><option value="making">Making+VA</option><option value="metal">Metal</option><option value="charges">Charges</option></Select>
                          </div>
                        </Field>
                      </div>
                    )}
                  </div>
                );
              })}
            </div>
          )}
        </div>

        {/* ------------------------------------------------ BOTTOM: old gold / silver exchange (docked under the bill) */}
        <div className="border-t border-slate-200 bg-white">
          <button type="button" className="flex w-full items-center gap-3 px-4 py-2.5 text-left hover:bg-slate-50" onClick={() => setShowEx(!showEx)} aria-expanded={showEx}>
            <RefreshCcw className="size-4 text-gold-600" />
            <span className="font-medium text-slate-800">Old gold / silver exchange</span>
            {exItems.length > 0 && <Badge tone="gold">{exItems.length} item{exItems.length > 1 ? 's' : ''}</Badge>}
            {approvedCredits.length > 0 && <Badge tone="emerald">{approvedCredits.length} approved credit{approvedCredits.length > 1 ? 's' : ''}</Badge>}
            <span className="flex-1" />
            {Number(p?.totals.exchange_credit) > 0 && <span className="num text-sm font-semibold text-emerald-700">−{money(p?.totals.exchange_credit)}</span>}
            {showEx ? <ChevronDown className="size-4 text-slate-500" /> : <ChevronUp className="size-4 text-slate-500" />}
          </button>
          {showEx && (
            <div className="max-h-[45vh] space-y-3 overflow-y-auto border-t border-slate-100 bg-slate-50/60 px-4 py-3">
              {approvedCredits.length > 0 && (
                <div className="rounded-lg bg-gold-50 p-3 text-sm">
                  <div className="mb-1 font-medium text-gold-700">Approved old gold credit</div>
                  <div className="grid gap-1 sm:grid-cols-2">
                    {approvedCredits.map((e) => (
                      <label key={e.id} className="flex items-center justify-between gap-2 rounded bg-white/60 px-2 py-1">
                        <span className="flex items-center gap-2"><input type="checkbox" checked={exIds.includes(e.id)} onChange={(ev) => setExIds(ev.target.checked ? [...exIds, e.id] : exIds.filter((x) => x !== e.id))} />{e.exchange_number}</span>
                        <span className="num">{money(e.available_credit)}</span>
                      </label>
                    ))}
                  </div>
                </div>
              )}
              <ExchangeEditor items={exItems} onChange={setExItems} preview={p?.exchange_items} />
            </div>
          )}
        </div>
      </div>

      {/* ------------------------------------------------ RIGHT: customer, totals, payment */}
      <aside className="flex min-h-0 flex-col bg-white">
        <div className="min-h-0 flex-1 space-y-4 overflow-y-auto p-4">
          <Field label="Customer"><CustomerPicker value={customer} onChange={setCustomer} /></Field>
          {customer && Number(customer.advance_balance) > 0 && (
            <Field label={`Use advance (available ${money(customer.advance_balance)})`}>
              <div className="flex gap-1.5"><NumInput value={advance} onChange={(e) => setAdvance(e.target.value)} /><Button size="sm" variant="outline" onClick={() => setAdvance(Math.min(Number(customer.advance_balance), Math.max(0, Number(p?.totals.invoice_total ?? 0) - Number(p?.totals.exchange_credit ?? 0) - Number(p?.totals.chit_applied ?? 0))).toFixed(2))}>Max</Button></div>
            </Field>
          )}
          {chits.length > 0 && (
            <div className="rounded-lg border border-emerald-200 bg-emerald-50/60 p-3 text-sm">
              <div className="mb-1.5 flex items-center gap-2 font-medium text-emerald-900"><PiggyBank className="size-4" />Chit scheme</div>
              <div className="space-y-1.5">
                {chits.map((c) => {
                  const v = c.valuation;
                  const applied = p?.chits?.find((x) => x.id === c.id);
                  return (
                    <label key={c.id} className={cn('flex items-start gap-2 rounded-md bg-white px-2 py-1.5', !v.eligible && 'opacity-60')}>
                      <input type="checkbox" className="mt-1" disabled={!v.eligible} checked={chitIds.includes(c.id)}
                        onChange={(ev) => setChitIds(ev.target.checked ? [...chitIds, c.id] : chitIds.filter((x) => x !== c.id))} />
                      <span className="min-w-0 flex-1">
                        <span className="flex justify-between gap-2"><span className="font-medium">{c.enrollment_number}</span><span className="num font-semibold text-emerald-700">{money(v.value)}</span></span>
                        <span className="block text-xs text-slate-500">
                          {c.scheme?.name} · {c.installments_paid}/{c.duration_months} paid{Number(v.bonus) > 0 ? ` · bonus ${money(v.bonus)}` : ''}
                          {c.scheme_type === 'weight' && ` · ${grams(c.total_weight)}`}
                        </span>
                        {!v.eligible && <span className="block text-xs text-amber-700">{v.reason}</span>}
                        {applied && Number(applied.to_advance) > 0 && <span className="block text-xs text-emerald-700">{money(applied.to_advance)} goes to advance</span>}
                      </span>
                    </label>
                  );
                })}
              </div>
            </div>
          )}
          <div className="rounded-lg border border-slate-200 p-3"><TotalsPanel p={p} loading={preview.isFetching} /></div>
          <Warnings list={p?.warnings} error={preview.error} />
          <ApprovalGate preview={p} ids={apIds} setIds={setApIds} />
          {isExcess ? <ExcessChoice excess={p!.totals.excess_credit} value={excess} onChange={setExcess} customer={customer} /> : lines.length > 0 && (
            <div>
              <div className="mb-1.5 flex items-center gap-2 text-sm font-medium text-slate-700"><Wallet className="size-4" />Payment</div>
              <PaymentPanel due={due} tenders={tenders} onChange={setTenders} />
            </div>
          )}
          <CreditToggle value={credit} onChange={setCredit} customer={customer} balance={balance} />
        </div>
        <div className="border-t border-slate-200 bg-slate-50 p-4">
          <div className="mb-3 flex items-end justify-between">
            <span className="text-sm font-medium text-slate-600">{isExcess ? 'Payable to customer' : 'Net payable'}</span>
            <span className="num text-3xl font-bold text-emerald-800">{money(isExcess ? p?.totals.excess_credit : due)}</span>
          </div>
          <Button size="xl" className="w-full" disabled={!ready} loading={checkout.isPending} onClick={doCheckout}>Complete sale <Kbd>F9</Kbd></Button>
          <div className="mt-2 grid grid-cols-3 gap-2">
            <Button variant="outline" size="sm" disabled={!lines.length} loading={hold.isPending && hold.variables === 'hold'} onClick={() => hold.mutate('hold')} icon={<PauseCircle className="size-4" />}>Hold</Button>
            <Button variant="outline" size="sm" disabled={!lines.length} onClick={() => hold.mutate('quotation')} icon={<FileText className="size-4" />}>Quotation</Button>
            <Button variant="ghost" size="sm" className="text-red-600" disabled={!lines.length} onClick={reset} icon={<Trash2 className="size-4" />}>Clear</Button>
          </div>
        </div>
      </aside>

      <TagPicker product={pickTags} onClose={() => setPickTags(null)} onPick={(t) => { addTag(t, pickTags?.name); setPickTags(null); scanRef.current?.focus(); }} />
      <HeldBills open={showHeld} onClose={() => setShowHeld(false)} onResume={(id) => { setShowHeld(false); nav(`/pos?resume=${id}`); location.reload(); }} />
      <SaleSuccessDialog sale={done} onNew={reset} />
    </div>
  );
}

function TagPicker({ product, onClose, onPick }: { product: ProductRow | null; onClose: () => void; onPick: (t: TagRow) => void }) {
  const q = useQuery({ queryKey: ['tags-pick', product?.id], queryFn: () => get<Paged<TagRow>>('/tags', { product_id: product!.id, per_page: 100, sort: 'tag_number' }), enabled: !!product });
  return (
    <Dialog open={!!product} onOpenChange={(o) => !o && onClose()} title={`Select tag – ${product?.name ?? ''}`} size="md">
      <div className="divide-y divide-slate-100">
        {(q.data?.data ?? []).map((t) => (
          <button key={t.id} onClick={() => onPick(t)} className="flex w-full items-center justify-between px-2 py-2 text-left text-sm hover:bg-emerald-50">
            <span className="font-medium">{t.tag_number}{t.huid && <span className="ml-2 text-xs text-slate-500">HUID {t.huid}</span>}</span>
            <span className="num text-slate-600">{grams(t.gross_weight)} gross · {grams(t.net_weight)} net</span>
          </button>
        ))}
        {q.data?.data.length === 0 && <Empty title="No tags in stock at this location" />}
      </div>
    </Dialog>
  );
}

function HeldBills({ open, onClose, onResume }: { open: boolean; onClose: () => void; onResume: (id: number) => void }) {
  const q = useQuery({ queryKey: ['held', open], queryFn: () => get<Paged<{ id: number; status: string; quotation_number: string | null; invoice_total: string; created_at: string; customer: { name: string } | null; cashier: string }>>('/sales', { status: 'held', per_page: 50 }), enabled: open });
  const qq = useQuery({ queryKey: ['quotes', open], queryFn: () => get<Paged<{ id: number; status: string; quotation_number: string | null; invoice_total: string; created_at: string; customer: { name: string } | null; cashier: string }>>('/sales', { status: 'quotation', per_page: 50 }), enabled: open });
  const rows = [...(q.data?.data ?? []), ...(qq.data?.data ?? [])];
  return (
    <Dialog open={open} onOpenChange={(o) => !o && onClose()} title="Held bills & quotations" size="md">
      <div className="divide-y divide-slate-100">
        {rows.map((r) => (
          <div key={r.id} className="flex items-center justify-between gap-2 py-2 text-sm">
            <div><div className="font-medium">{r.quotation_number ?? `Held #${r.id}`} · {r.customer?.name ?? 'Walk-in'}</div><div className="text-xs text-slate-500">{r.cashier} · {new Date(r.created_at).toLocaleString('en-IN')}</div></div>
            <div className="flex items-center gap-2"><span className="num">{money(r.invoice_total)}</span><Button size="xs" onClick={() => onResume(r.id)}>Resume</Button></div>
          </div>
        ))}
        {rows.length === 0 && <Empty title="No held bills" />}
      </div>
    </Dialog>
  );
}
