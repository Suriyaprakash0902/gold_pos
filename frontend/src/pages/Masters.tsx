import { useMutation, useQueryClient } from '@tanstack/react-query';
import { Pencil, Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import { Badge, Button, Card, Dialog, Field, Input, NumInput, PageHeader, Segmented, Select, StatusBadge, Tabs, Toggle } from '@/components/ui';
import { del, errMsg, post, put } from '@/lib/api';
import { useMasters, type Category, type Purity, type TaxRate } from '@/lib/hooks';
import { useCan } from '@/store/session';

export default function Masters() {
  const can = useCan();
  const masters = useMasters();
  const qc = useQueryClient();
  const [tab, setTab] = useState(can('purities.manage') ? 'purities' : 'categories');
  const [metalId, setMetalId] = useState<number | null>(null);
  const metals = masters.data?.metals ?? [];
  const mid = metalId ?? metals[0]?.id;
  const [pur, setPur] = useState<Partial<Purity> | null>(null);
  const [cat, setCat] = useState<Partial<Category> | null>(null);
  const [tax, setTax] = useState<Partial<TaxRate> | null>(null);
  const refresh = () => { qc.invalidateQueries({ queryKey: ['masters'] }); qc.invalidateQueries({ queryKey: ['rates'] }); };
  const ok = (msg: string) => () => { toast.success(msg); refresh(); setPur(null); setCat(null); setTax(null); };
  const savePur = useMutation({ mutationFn: (p: Partial<Purity>) => (p.id ? put(`/purities/${p.id}`, p) : post('/purities', { ...p, metal_id: mid })), onSuccess: ok('Purity saved'), onError: (e) => toast.error(errMsg(e)) });
  const saveCat = useMutation({ mutationFn: (c: Partial<Category>) => (c.id ? put(`/categories/${c.id}`, c) : post('/categories', { ...c, metal_id: mid })), onSuccess: ok('Category saved'), onError: (e) => toast.error(errMsg(e)) });
  const delCat = useMutation({ mutationFn: (id: number) => del(`/categories/${id}`), onSuccess: ok('Deleted'), onError: (e) => toast.error(errMsg(e)) });
  const saveTax = useMutation({ mutationFn: (t: Partial<TaxRate>) => (t.id ? put(`/tax-rates/${t.id}`, t) : post('/tax-rates', t)), onSuccess: ok('Tax rate saved'), onError: (e) => toast.error(errMsg(e)) });
  const purities = (masters.data?.purities ?? []).filter((p) => p.metal_id === mid);
  const cats = (masters.data?.categories ?? []).filter((c) => c.metal_id === mid);
  const parents = cats.filter((c) => !c.parent_id);
  return (
    <div className="mx-auto max-w-5xl p-4 lg:p-6">
      <PageHeader title="Categories & Purities" subtitle="Purities and categories are per metal. Product forms only show what matches the selected metal." />
      <Tabs value={tab} onValueChange={setTab} tabs={[...(can('purities.manage') ? [{ value: 'purities', label: 'Purities' }] : []), ...(can('categories.manage') ? [{ value: 'categories', label: 'Categories' }] : []), ...(can('settings.manage') ? [{ value: 'tax', label: 'GST rates' }] : [])]} />
      {tab !== 'tax' && <div className="mb-3"><Segmented value={String(mid)} onChange={(v) => setMetalId(Number(v))} options={metals.map((m) => ({ value: String(m.id), label: m.name }))} /></div>}
      {tab === 'purities' && (
        <Card title="Purity grades" actions={<Button size="sm" onClick={() => setPur({ label: '', fineness: '', is_active: true, is_reference: false, sort: purities.length })} icon={<Plus className="size-4" />}>Add purity</Button>} bodyClass="p-0">
          <table className="w-full text-sm"><thead className="bg-slate-50 text-xs uppercase text-slate-500"><tr><th className="px-3 py-2 text-left">Label</th><th className="text-right">Karat</th><th className="text-right">Fineness (‰)</th><th className="text-right">Factor</th><th className="px-3 text-left">Flags</th><th /></tr></thead>
            <tbody className="divide-y divide-slate-100">{purities.map((p) => (
              <tr key={p.id}><td className="px-3 py-2 font-medium">{p.label}</td><td className="num text-right">{p.karat ? Number(p.karat) : '—'}</td><td className="num text-right">{Number(p.fineness)}</td><td className="num text-right">{Number(p.conversion_factor)}</td>
                <td className="px-3">{p.is_reference && <Badge tone="gold">Reference for derived rates</Badge>} {!p.is_active && <StatusBadge status="inactive" />}</td>
                <td className="px-3 text-right"><Button size="xs" variant="ghost" onClick={() => setPur(p)} aria-label="Edit"><Pencil className="size-3.5" /></Button></td></tr>
            ))}</tbody></table>
        </Card>
      )}
      {tab === 'categories' && (
        <Card title="Category tree" actions={<Button size="sm" onClick={() => setCat({ name: '', parent_id: null, is_active: true, default_hsn: '7113' })} icon={<Plus className="size-4" />}>Add category</Button>}>
          <div className="space-y-2">{parents.map((c) => (
            <div key={c.id} className="rounded-md border border-slate-200">
              <div className="flex items-center gap-2 px-3 py-2"><span className="flex-1 font-medium">{c.name} <span className="text-xs text-slate-400">HSN {c.default_hsn}</span> {!c.is_active && <StatusBadge status="inactive" />}</span>
                <Button size="xs" variant="ghost" onClick={() => setCat({ name: '', parent_id: c.id, is_active: true, default_hsn: c.default_hsn })}>+ Sub</Button>
                <Button size="xs" variant="ghost" onClick={() => setCat(c)} aria-label="Edit"><Pencil className="size-3.5" /></Button>
                <Button size="xs" variant="ghost" className="text-red-600" onClick={() => confirm(`Delete ${c.name}?`) && delCat.mutate(c.id)} aria-label="Delete"><Trash2 className="size-3.5" /></Button></div>
              {cats.filter((s) => s.parent_id === c.id).map((s) => (
                <div key={s.id} className="flex items-center gap-2 border-t border-slate-100 py-1.5 pl-8 pr-3 text-sm"><span className="flex-1">{s.name}</span>
                  <Button size="xs" variant="ghost" onClick={() => setCat(s)} aria-label="Edit"><Pencil className="size-3.5" /></Button>
                  <Button size="xs" variant="ghost" className="text-red-600" onClick={() => delCat.mutate(s.id)} aria-label="Delete"><Trash2 className="size-3.5" /></Button></div>
              ))}
            </div>
          ))}</div>
        </Card>
      )}
      {tab === 'tax' && (
        <Card title="GST rates by HSN" actions={<Button size="sm" onClick={() => setTax({ name: '', hsn_code: '', rate: '3', applies_to: 'goods', is_active: true, is_default: false })} icon={<Plus className="size-4" />}>Add rate</Button>} bodyClass="p-0">
          <table className="w-full text-sm"><thead className="bg-slate-50 text-xs uppercase text-slate-500"><tr><th className="px-3 py-2 text-left">Name</th><th className="text-left">HSN / SAC</th><th className="text-right">Rate</th><th className="px-3 text-left">Applies to</th><th /></tr></thead>
            <tbody className="divide-y divide-slate-100">{(masters.data?.tax_rates ?? []).map((t) => (
              <tr key={t.id}><td className="px-3 py-2">{t.name} {t.is_default && <Badge tone="emerald">default</Badge>}</td><td>{t.hsn_code}</td><td className="num text-right">{Number(t.rate)}%</td><td className="px-3">{t.applies_to}</td>
                <td className="px-3 text-right"><Button size="xs" variant="ghost" onClick={() => setTax(t)} aria-label="Edit"><Pencil className="size-3.5" /></Button></td></tr>
            ))}</tbody></table>
        </Card>
      )}

      <Dialog open={!!pur} onOpenChange={(o) => !o && setPur(null)} size="sm" title={pur?.id ? `Edit ${pur.label}` : 'New purity'}
        footer={<Button loading={savePur.isPending} onClick={() => pur && savePur.mutate(pur)}>Save</Button>}>
        {pur && <div className="grid gap-3">
          <Field label="Label" required><Input value={pur.label ?? ''} onChange={(e) => setPur({ ...pur, label: e.target.value })} placeholder="22K / 925" /></Field>
          <div className="grid grid-cols-2 gap-3"><Field label="Karat"><NumInput value={pur.karat ?? ''} onChange={(e) => setPur({ ...pur, karat: e.target.value })} /></Field>
            <Field label="Fineness (parts per 1000)" required hint="e.g. 916, 999.9"><NumInput value={pur.fineness ?? ''} onChange={(e) => setPur({ ...pur, fineness: e.target.value })} /></Field></div>
          <Toggle checked={!!pur.is_reference} onChange={(v) => setPur({ ...pur, is_reference: v })} label="Reference purity (other rates derive from this)" />
          <Toggle checked={!!pur.is_active} onChange={(v) => setPur({ ...pur, is_active: v })} label="Active" />
        </div>}
      </Dialog>
      <Dialog open={!!cat} onOpenChange={(o) => !o && setCat(null)} size="sm" title={cat?.id ? `Edit ${cat.name}` : cat?.parent_id ? 'New subcategory' : 'New category'}
        footer={<Button loading={saveCat.isPending} onClick={() => cat && saveCat.mutate(cat)}>Save</Button>}>
        {cat && <div className="grid gap-3">
          <Field label="Name" required><Input value={cat.name ?? ''} onChange={(e) => setCat({ ...cat, name: e.target.value })} /></Field>
          <Field label="Parent"><Select value={cat.parent_id ?? ''} onChange={(e) => setCat({ ...cat, parent_id: Number(e.target.value) || null })} placeholder="— Top level —">{parents.filter((p) => p.id !== cat.id).map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}</Select></Field>
          <Field label="Default HSN"><Input value={cat.default_hsn ?? ''} onChange={(e) => setCat({ ...cat, default_hsn: e.target.value })} /></Field>
          <Toggle checked={!!cat.is_active} onChange={(v) => setCat({ ...cat, is_active: v })} label="Active" />
        </div>}
      </Dialog>
      <Dialog open={!!tax} onOpenChange={(o) => !o && setTax(null)} size="sm" title="GST rate" footer={<Button loading={saveTax.isPending} onClick={() => tax && saveTax.mutate(tax)}>Save</Button>}>
        {tax && <div className="grid gap-3">
          <Field label="Name" required><Input value={tax.name ?? ''} onChange={(e) => setTax({ ...tax, name: e.target.value })} /></Field>
          <div className="grid grid-cols-2 gap-3"><Field label="HSN / SAC" required><Input value={tax.hsn_code ?? ''} onChange={(e) => setTax({ ...tax, hsn_code: e.target.value })} /></Field>
            <Field label="Rate %" required><NumInput value={tax.rate ?? ''} onChange={(e) => setTax({ ...tax, rate: e.target.value })} /></Field></div>
          <Field label="Applies to"><Select value={tax.applies_to} onChange={(e) => setTax({ ...tax, applies_to: e.target.value })}><option value="goods">Goods (jewellery)</option><option value="service">Service / repair</option><option value="job_work">Job work</option></Select></Field>
          <Toggle checked={!!tax.is_default} onChange={(v) => setTax({ ...tax, is_default: v })} label="Default for products without a rate" />
          <Toggle checked={!!tax.is_active} onChange={(v) => setTax({ ...tax, is_active: v })} label="Active" />
        </div>}
      </Dialog>
    </div>
  );
}
