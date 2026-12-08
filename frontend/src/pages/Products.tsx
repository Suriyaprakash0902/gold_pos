import { useMutation, useQueryClient } from '@tanstack/react-query';
import { Copy, Download, Pencil, Plus, Tag, Upload } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';
import { DataTable, type Col } from '@/components/DataTable';
import { useDebounced } from '@/components/SearchSelect';
import { Badge, Button, Dialog, Field, Input, NumInput, PageHeader, Select, StatusBadge, Tabs, Textarea, Toggle } from '@/components/ui';
import { ApiError, download, errMsg, http, post, put } from '@/lib/api';
import { printLabels } from '@/lib/barcode';
import { dateTime, grams, label, money } from '@/lib/format';
import { useMasters } from '@/lib/hooks';
import { useCan } from '@/store/session';

export type Product = {
  id: number; name: string; sku: string; barcode: string | null; metal_id: number; category_id: number; subcategory_id: number | null; purity_id: number; tax_rate_id: number | null; supplier_id: number | null;
  hsn_code: string; stock_type: 'tagged' | 'bulk'; va_type: string; va_value: string; making_type: string; making_value: string; stone_charge: string; hallmark_charge: string; hallmark_required: boolean;
  reorder_weight: string; reorder_qty: number; description: string | null; status: string; metal?: { code: string; name: string }; purity?: { label: string }; category?: { name: string }; subcategory?: { name: string } | null;
  stock_qty?: string; stock_net?: string; stock_fine?: string; stock_cost?: string;
};
type TagRow = { id: number; tag_number: string; huid: string | null; product_name: string; gross_weight: string; stone_weight: string; net_weight: string; fine_weight: string; status: string; received_at: string; cost_amount?: string };

export default function Products() {
  const can = useCan();
  const masters = useMasters();
  const qc = useQueryClient();
  const [tab, setTab] = useState('products');
  const [q, setQ] = useState('');
  const dq = useDebounced(q);
  const [metal, setMetal] = useState<number | ''>('');
  const [cat, setCat] = useState<number | ''>('');
  const [purity, setPurity] = useState<number | ''>('');
  const [inStock, setInStock] = useState(false);
  const [low, setLow] = useState(false);
  const [edit, setEdit] = useState<Product | 'new' | null>(null);
  const [importing, setImporting] = useState(false);
  const [tagStatus, setTagStatus] = useState('in_stock');
  const m = masters.data;
  const cats = (m?.categories ?? []).filter((c) => !c.parent_id && (!metal || c.metal_id === metal));
  const purs = (m?.purities ?? []).filter((p) => !metal || p.metal_id === metal);
  const dup = useMutation({ mutationFn: (p: Product) => post(`/products/${p.id}/duplicate`), onSuccess: () => { toast.success('Duplicated'); qc.invalidateQueries({ queryKey: ['table'] }); }, onError: (e) => toast.error(errMsg(e)) });

  const cols: Col<Product>[] = [
    { header: 'Product', sortKey: 'name', cell: ({ row: { original: r } }) => <div><div className="font-medium">{r.name}</div><div className="text-xs text-slate-500">{r.sku}{r.barcode && ` · ${r.barcode}`}</div></div> },
    { header: 'Metal / purity', cell: ({ row: { original: r } }) => <Badge tone={r.metal?.code === 'silver' ? 'silver' : 'gold'}>{r.metal?.name} {r.purity?.label}</Badge> },
    { header: 'Category', cell: ({ row: { original: r } }) => <span>{r.category?.name}{r.subcategory && <span className="text-slate-400"> › {r.subcategory.name}</span>}</span> },
    { header: 'Type', cell: ({ row: { original: r } }) => label(r.stock_type) },
    { header: 'Stock here', align: 'right', cell: ({ row: { original: r } }) => <div>{grams(r.stock_net)}<div className="text-xs text-slate-500">{Number(r.stock_qty)} pcs</div></div> },
    ...(can('products.view_cost') ? [{ header: 'Stock cost', align: 'right', cell: ({ row: { original: r } }) => money(r.stock_cost) } as Col<Product>] : []),
    { header: 'Making', cell: ({ row: { original: r } }) => <span className="text-xs">VA {Number(r.va_value)}{r.va_type === 'percent' ? '%' : r.va_type === 'grams' ? 'g' : ''} · {label(r.making_type)} {Number(r.making_value)}</span> },
    { header: 'Status', cell: ({ row: { original: r } }) => <StatusBadge status={r.status} /> },
    { header: '', id: 'act', cell: ({ row: { original: r } }) => (
      <div className="flex justify-end gap-1">
        {can('products.update') && <Button size="xs" variant="ghost" onClick={(e) => { e.stopPropagation(); setEdit(r); }} aria-label="Edit"><Pencil className="size-3.5" /></Button>}
        {can('products.create') && <Button size="xs" variant="ghost" onClick={(e) => { e.stopPropagation(); dup.mutate(r); }} aria-label="Duplicate"><Copy className="size-3.5" /></Button>}
      </div>) },
  ];
  const tcols: Col<TagRow>[] = [
    { header: 'Tag', sortKey: 'tag_number', cell: ({ row: { original: r } }) => <div className="font-medium">{r.tag_number}{r.huid && <div className="text-xs text-slate-500">HUID {r.huid}</div>}</div> },
    { header: 'Product', cell: ({ row: { original: r } }) => r.product_name },
    { header: 'Gross', align: 'right', cell: ({ row: { original: r } }) => grams(r.gross_weight) },
    { header: 'Stone', align: 'right', cell: ({ row: { original: r } }) => grams(r.stone_weight) },
    { header: 'Net', align: 'right', sortKey: 'net_weight', cell: ({ row: { original: r } }) => grams(r.net_weight) },
    ...(can('products.view_cost') ? [{ header: 'Cost', align: 'right', cell: ({ row: { original: r } }) => money(r.cost_amount) } as Col<TagRow>] : []),
    { header: 'Received', sortKey: 'received_at', cell: ({ row: { original: r } }) => <span className="text-xs">{dateTime(r.received_at)}</span> },
    { header: 'Status', cell: ({ row: { original: r } }) => <StatusBadge status={r.status} /> },
    { header: '', id: 'lbl', cell: ({ row: { original: r } }) => <Button size="xs" variant="ghost" onClick={() => printLabels([{ code: r.tag_number, line1: r.product_name, line2: `G ${r.gross_weight} N ${r.net_weight}${r.huid ? ' ' + r.huid : ''}` }])} aria-label="Print label"><Tag className="size-3.5" /></Button> },
  ];

  return (
    <div className="p-4 lg:p-6">
      <PageHeader title="Products" subtitle="Product definitions are shared across locations; stock is per location."
        actions={<>
          {can('products.import') && <><Button variant="outline" onClick={() => download('/products/export', undefined, 'products.csv')} icon={<Download className="size-4" />}>Export</Button>
            <Button variant="outline" onClick={() => setImporting(true)} icon={<Upload className="size-4" />}>Import</Button></>}
          {can('products.create') && <Button onClick={() => setEdit('new')} icon={<Plus className="size-4" />}>New product</Button>}
        </>} />
      <Tabs value={tab} onValueChange={setTab} tabs={[{ value: 'products', label: 'Products' }, { value: 'tags', label: 'Tagged items' }]} />
      {tab === 'products' ? (
        <DataTable<Product> endpoint="/products" columns={cols} defaultSort="name" onRowClick={can('products.update') ? (r) => setEdit(r) : undefined}
          params={{ q: dq, metal_id: metal, category_id: cat, purity_id: purity, in_stock: inStock ? 1 : undefined, low_stock: low ? 1 : undefined }}
          toolbar={<>
            <Input className="w-56" placeholder="Name / SKU / barcode" value={q} onChange={(e) => setQ(e.target.value)} />
            <Select className="w-32" value={metal} onChange={(e) => { setMetal(Number(e.target.value) || ''); setCat(''); setPurity(''); }} placeholder="All metals">{m?.metals.map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}</Select>
            <Select className="w-40" value={cat} onChange={(e) => setCat(Number(e.target.value) || '')} placeholder="All categories">{cats.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}</Select>
            <Select className="w-28" value={purity} onChange={(e) => setPurity(Number(e.target.value) || '')} placeholder="Purity">{purs.map((p) => <option key={p.id} value={p.id}>{p.label}</option>)}</Select>
            <Toggle checked={inStock} onChange={setInStock} label="In stock" />
            <Toggle checked={low} onChange={setLow} label="Low stock" />
          </>} />
      ) : (
        <DataTable<TagRow> endpoint="/tags" columns={tcols} params={{ q: dq, status: tagStatus }} toolbar={<>
          <Input className="w-56" placeholder="Tag / HUID" value={q} onChange={(e) => setQ(e.target.value)} />
          <Select className="w-44" value={tagStatus} onChange={(e) => setTagStatus(e.target.value)}>{['in_stock', 'sold', 'in_transit', 'pending_inspection', 'damaged', 'all'].map((s) => <option key={s} value={s}>{label(s)}</option>)}</Select>
        </>} />
      )}
      <ProductDialog product={edit} onClose={() => setEdit(null)} />
      <ImportDialog open={importing} onClose={() => setImporting(false)} />
    </div>
  );
}

const empty = { name: '', sku: '', barcode: '', metal_id: '' as number | '', category_id: '' as number | '', subcategory_id: '' as number | '', purity_id: '' as number | '', tax_rate_id: '' as number | '',
  hsn_code: '', stock_type: 'tagged', va_type: 'percent', va_value: '0', making_type: 'per_gram', making_value: '0', stone_charge: '0', hallmark_charge: '0', hallmark_required: false, reorder_weight: '0', reorder_qty: 0, description: '', status: 'active' };

export function ProductDialog({ product, onClose, onSaved }: { product: Product | 'new' | null; onClose: () => void; onSaved?: (p: Product) => void }) {
  const masters = useMasters();
  const qc = useQueryClient();
  const [f, setF] = useState(empty);
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const isNew = product === 'new';
  useEffect(() => {
    if (!product) return;
    setErrors({});
    if (product === 'new') setF({ ...empty, metal_id: masters.data?.metals[0]?.id ?? '' });
    else setF({ ...empty, ...Object.fromEntries(Object.entries(product).map(([k, v]) => [k, v ?? ''])) } as typeof empty);
  }, [product]); // eslint-disable-line react-hooks/exhaustive-deps
  const m = masters.data;
  const cats = (m?.categories ?? []).filter((c) => c.metal_id === f.metal_id && !c.parent_id && c.is_active);
  const subs = (m?.categories ?? []).filter((c) => c.parent_id === f.category_id && c.is_active);
  const purs = (m?.purities ?? []).filter((p) => p.metal_id === f.metal_id && p.is_active);
  // Changing metal resets incompatible selections.
  const setMetal = (id: number | '') => setF({ ...f, metal_id: id, category_id: '', subcategory_id: '', purity_id: '' });
  const save = useMutation({
    mutationFn: () => {
      const body = { ...f, sku: f.sku || undefined, barcode: f.barcode || undefined, subcategory_id: f.subcategory_id || null, tax_rate_id: f.tax_rate_id || null, hsn_code: f.hsn_code || undefined };
      return isNew ? post<{ data: Product }>('/products', body) : put<{ data: Product }>(`/products/${(product as Product).id}`, body);
    },
    onSuccess: (r) => { toast.success(isNew ? 'Product created' : 'Product updated'); qc.invalidateQueries({ queryKey: ['table'] }); onSaved?.(r.data); onClose(); },
    onError: (e) => { if (e instanceof ApiError) setErrors(e.errors ?? {}); toast.error(errMsg(e)); },
  });
  const er = (k: string) => errors[k]?.[0];
  return (
    <Dialog open={!!product} onOpenChange={(o) => !o && onClose()} size="lg" title={isNew ? 'New product' : `Edit ${f.name}`}
      footer={<><Button variant="ghost" onClick={onClose}>Cancel</Button><Button loading={save.isPending} onClick={() => save.mutate()}>Save</Button></>}>
      <div className="grid gap-3 sm:grid-cols-4">
        <Field label="1. Metal" required error={er('metal_id')}><Select value={f.metal_id} onChange={(e) => setMetal(Number(e.target.value) || '')}>{m?.metals.map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}</Select></Field>
        <Field label="2. Category" required error={er('category_id')}><Select value={f.category_id} placeholder="Select" onChange={(e) => { const id = Number(e.target.value) || ''; setF({ ...f, category_id: id, subcategory_id: '', hsn_code: cats.find((c) => c.id === id)?.default_hsn ?? f.hsn_code }); }}>{cats.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}</Select></Field>
        <Field label="3. Subcategory" error={er('subcategory_id')}><Select value={f.subcategory_id} placeholder={subs.length ? 'Optional' : '—'} disabled={!subs.length} onChange={(e) => setF({ ...f, subcategory_id: Number(e.target.value) || '' })}>{subs.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}</Select></Field>
        <Field label="4. Purity" required error={er('purity_id')}><Select value={f.purity_id} placeholder="Select" onChange={(e) => setF({ ...f, purity_id: Number(e.target.value) || '' })}>{purs.map((p) => <option key={p.id} value={p.id}>{p.label} ({Number(p.fineness)})</option>)}</Select></Field>
        <Field label="Product name" required className="sm:col-span-2" error={er('name')}><Input value={f.name} onChange={(e) => setF({ ...f, name: e.target.value })} /></Field>
        <Field label="SKU" hint="Auto if blank" error={er('sku')}><Input value={f.sku} onChange={(e) => setF({ ...f, sku: e.target.value })} disabled={!isNew} /></Field>
        <Field label="Barcode" error={er('barcode')}><Input value={f.barcode} onChange={(e) => setF({ ...f, barcode: e.target.value })} /></Field>
        <Field label="Stock type" hint={f.stock_type === 'tagged' ? 'Each piece has its own tag & weight' : 'Weight-based pool (coins, loose)'}><Select value={f.stock_type} disabled={!isNew} onChange={(e) => setF({ ...f, stock_type: e.target.value })}><option value="tagged">Tagged items</option><option value="bulk">Bulk / weight pool</option></Select></Field>
        <Field label="HSN" error={er('hsn_code')}><Input value={f.hsn_code} onChange={(e) => setF({ ...f, hsn_code: e.target.value })} placeholder="7113" /></Field>
        <Field label="GST rate"><Select value={f.tax_rate_id} placeholder="Default" onChange={(e) => setF({ ...f, tax_rate_id: Number(e.target.value) || '' })}>{m?.tax_rates.filter((t) => t.is_active).map((t) => <option key={t.id} value={t.id}>{t.name} ({Number(t.rate)}%)</option>)}</Select></Field>
        <Field label="Status"><Select value={f.status} onChange={(e) => setF({ ...f, status: e.target.value })}><option value="active">Active</option><option value="inactive">Inactive</option></Select></Field>
        <Field label="Default VA"><Select value={f.va_type} onChange={(e) => setF({ ...f, va_type: e.target.value })}><option value="percent">Percent</option><option value="grams">Grams</option><option value="fixed">Fixed ₹</option><option value="none">None</option></Select></Field>
        <Field label="VA value"><NumInput value={f.va_value} onChange={(e) => setF({ ...f, va_value: e.target.value })} /></Field>
        <Field label="Making type"><Select value={f.making_type} onChange={(e) => setF({ ...f, making_type: e.target.value })}><option value="per_gram">₹ / gram</option><option value="fixed">Fixed / piece</option><option value="percent_metal">% of metal</option><option value="percent_metal_va">% of metal+VA</option><option value="none">None</option></Select></Field>
        <Field label="Making value"><NumInput value={f.making_value} onChange={(e) => setF({ ...f, making_value: e.target.value })} /></Field>
        <Field label="Stone charge ₹"><NumInput value={f.stone_charge} onChange={(e) => setF({ ...f, stone_charge: e.target.value })} /></Field>
        <Field label="Hallmark charge ₹"><NumInput value={f.hallmark_charge} onChange={(e) => setF({ ...f, hallmark_charge: e.target.value })} /></Field>
        <Field label="Reorder below (g)"><NumInput value={f.reorder_weight} onChange={(e) => setF({ ...f, reorder_weight: e.target.value })} /></Field>
        <Field label="Reorder below (pcs)"><NumInput value={String(f.reorder_qty)} onChange={(e) => setF({ ...f, reorder_qty: Number(e.target.value) || 0 })} /></Field>
        <Field label="Description" className="sm:col-span-4"><Textarea value={f.description} onChange={(e) => setF({ ...f, description: e.target.value })} /></Field>
        <div className="sm:col-span-4"><Toggle checked={!!f.hallmark_required} onChange={(v) => setF({ ...f, hallmark_required: v })} label="Hallmark / HUID required" /></div>
      </div>
    </Dialog>
  );
}

function ImportDialog({ open, onClose }: { open: boolean; onClose: () => void }) {
  const ref = useRef<HTMLInputElement>(null);
  const qc = useQueryClient();
  const [res, setRes] = useState<{ message: string; valid_rows: number; errors: { line: number; errors: string[] }[] } | null>(null);
  const [busy, setBusy] = useState(false);
  const upload = async (dry: boolean) => {
    const file = ref.current?.files?.[0];
    if (!file) return toast.error('Choose a CSV file');
    const fd = new FormData();
    fd.append('file', file);
    fd.append('dry_run', dry ? '1' : '0');
    setBusy(true);
    try {
      const r = await http.post('/products/import', fd);
      setRes(r.data);
      if (!dry) { toast.success(r.data.message); qc.invalidateQueries({ queryKey: ['table'] }); }
    } catch (e) {
      const err = e as ApiError;
      setRes({ message: err.message, valid_rows: 0, errors: Array.isArray(err.errors) ? (err.errors as unknown as { line: number; errors: string[] }[]) : [] });
    } finally { setBusy(false); }
  };
  return (
    <Dialog open={open} onOpenChange={(o) => { if (!o) { onClose(); setRes(null); } }} title="Import products (CSV)" size="md"
      description="Columns: name, metal (gold/silver), category, subcategory, purity (22K, 925…), stock_type (tagged/bulk), sku, barcode, hsn_code, va_type, va_value, making_type, making_value, stone_charge. Nothing is imported if any row has errors."
      footer={<><Button variant="outline" loading={busy} onClick={() => upload(true)}>Validate</Button><Button loading={busy} onClick={() => upload(false)}>Import</Button></>}>
      <input ref={ref} type="file" accept=".csv,text/csv" className="block w-full text-sm" />
      {res && (
        <div className="mt-3 rounded-md bg-slate-50 p-3 text-sm">
          <div className="font-medium">{res.message} ({res.valid_rows} valid rows)</div>
          {res.errors?.slice(0, 30).map((e) => <div key={e.line} className="text-red-600">Line {e.line}: {e.errors.join(', ')}</div>)}
        </div>
      )}
    </Dialog>
  );
}
