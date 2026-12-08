import { useMutation, useQueryClient } from '@tanstack/react-query';
import { Save } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import { DataTable, type Col } from '@/components/DataTable';
import { Badge, Button, Card, Field, NumInput, PageHeader, Segmented, Select, Skeleton, Tabs, Textarea } from '@/components/ui';
import { errMsg, post } from '@/lib/api';
import { cn, dateTime, label, money } from '@/lib/format';
import { useRates, type CurrentRate } from '@/lib/hooks';
import { useCan, useSession } from '@/store/session';

type Hist = { id: number; purity: { label: string }; metal: { name: string }; rate_type: string; rate_per_gram: string; input_unit: string; input_value: string; source: string; effective_from: string; creator: { name: string } | null; location: { name: string } | null; remarks: string | null };

export default function Rates() {
  const can = useCan();
  const rates = useRates();
  const me = useSession((s) => s.me);
  const qc = useQueryClient();
  const [tab, setTab] = useState('today');
  const [unit, setUnit] = useState<'gram' | '10g' | 'kg'>('gram');
  const [scope, setScope] = useState<number | ''>('');
  const [vals, setVals] = useState<Record<string, string>>({});
  const [remarks, setRemarks] = useState('');
  const canEdit = can('metal_rates.create', 'metal_rates.update');
  const entries = Object.entries(vals).filter(([, v]) => Number(v) > 0).map(([k, v]) => { const [pid, type] = k.split(':'); return { purity_id: Number(pid), rate_type: type, input_unit: unit, input_value: v }; });
  const m = useMutation({
    mutationFn: () => post<{ data: { created: number } }>('/metal-rates', { entries, location_id: scope || null, remarks }),
    onSuccess: (r) => { toast.success(`${r.data.created} rate(s) saved`); setVals({}); setRemarks(''); qc.invalidateQueries({ queryKey: ['rates'] }); qc.invalidateQueries({ queryKey: ['dashboard'] }); qc.invalidateQueries({ queryKey: ['table'] }); },
    onError: (e) => toast.error(errMsg(e)),
  });
  const per = (v?: string | null) => (v ? Number(v) * (unit === '10g' ? 10 : unit === 'kg' ? 1000 : 1) : null);
  const groups = (rates.data ?? []).reduce<Record<string, CurrentRate[]>>((a, r) => ((a[r.metal] ??= []).push(r), a), {});
  // Derived preview: what other purities become if the reference rate is changed now.
  const derivedPreview = (r: CurrentRate, type: 'sell' | 'buy') => {
    const ref = rates.data?.find((x) => x.metal_id === r.metal_id && x.is_reference);
    const refNew = ref && vals[`${ref.purity_id}:${type}`];
    if (!ref || !refNew || r.is_reference || r[type]?.source !== 'derived') return null;
    return (Number(refNew) * Number(r.fineness)) / Number(ref.fineness);
  };
  const hcols: Col<Hist>[] = [
    { header: 'Effective', cell: ({ row: { original: r } }) => <span className="text-xs">{dateTime(r.effective_from)}</span> },
    { header: 'Metal', cell: ({ row: { original: r } }) => `${r.metal?.name} ${r.purity?.label}` },
    { header: 'Type', cell: ({ row: { original: r } }) => <Badge tone={r.rate_type === 'sell' ? 'emerald' : 'sky'}>{r.rate_type === 'sell' ? 'Selling' : 'Buying'}</Badge> },
    { header: 'Per gram', align: 'right', cell: ({ row: { original: r } }) => <b>{money(r.rate_per_gram)}</b> },
    { header: 'Entered as', align: 'right', cell: ({ row: { original: r } }) => <span className="text-xs">{money(r.input_value)} / {r.input_unit}</span> },
    { header: 'Scope', cell: ({ row: { original: r } }) => r.location?.name ?? 'All locations' },
    { header: 'By', cell: ({ row: { original: r } }) => <span className="text-xs">{r.creator?.name} {r.remarks && `· ${r.remarks}`}</span> },
  ];
  return (
    <div className="mx-auto max-w-6xl p-4 lg:p-6">
      <PageHeader title="Daily Metal Rates" subtitle="Rates are versioned – every change is kept. Past invoices always keep the rate they were billed at." />
      <Tabs value={tab} onValueChange={setTab} tabs={[{ value: 'today', label: "Today's rates" }, { value: 'history', label: 'History' }]} />
      {tab === 'today' ? (
        <div className="space-y-4">
          {canEdit && (
            <div className="flex flex-wrap items-center gap-3">
              <Segmented value={unit} onChange={setUnit} options={[{ value: 'gram', label: 'Per gram' }, { value: '10g', label: 'Per 10 g' }, { value: 'kg', label: 'Per kg' }]} />
              <Select className="w-52" value={scope} onChange={(e) => setScope(Number(e.target.value) || '')}><option value="">All locations (business-wide)</option>{me?.locations?.map((l) => <option key={l.id} value={l.id}>Only {l.name}</option>)}</Select>
              <span className="text-xs text-slate-500">Tip: enter only the reference purity (24K / 999) – others are derived automatically unless you set them.</span>
            </div>
          )}
          {rates.isLoading ? <Skeleton className="h-64" /> : Object.entries(groups).map(([metal, list]) => (
            <Card key={metal} title={<span className={metal === 'Gold' ? 'text-gold-700' : 'text-silver-600'}>{metal}</span>} bodyClass="p-0">
              <table className="w-full text-sm">
                <thead className="bg-slate-50 text-xs uppercase text-slate-500"><tr><th className="px-3 py-2 text-left">Purity</th><th className="px-3 text-right">Selling now</th>{canEdit && <th className="w-40 px-3">New selling</th>}<th className="px-3 text-right">Buying now</th>{canEdit && <th className="w-40 px-3">New buying</th>}<th className="px-3 text-left">Source</th></tr></thead>
                <tbody className="divide-y divide-slate-100">
                  {list.map((r) => {
                    const ds = derivedPreview(r, 'sell'); const db = derivedPreview(r, 'buy');
                    return (
                      <tr key={r.purity_id} className={cn(r.is_reference && 'bg-gold-50/40')}>
                        <td className="px-3 py-2 font-medium">{r.label} <span className="text-xs text-slate-400">({Number(r.fineness)})</span>{r.is_reference && <Badge tone="gold" className="ml-1">reference</Badge>}</td>
                        <td className="num px-3 text-right">{r.sell ? money(per(r.sell.rate_per_gram)) : <span className="text-red-600">not set</span>}{ds && <div className="text-xs text-emerald-700">→ {money(ds)}</div>}{r.sell && !r.sell.is_current && <div className="text-xs text-red-600">old</div>}</td>
                        {canEdit && <td className="px-3 py-1"><NumInput className="h-8" value={vals[`${r.purity_id}:sell`] ?? ''} onChange={(e) => setVals({ ...vals, [`${r.purity_id}:sell`]: e.target.value })} /></td>}
                        <td className="num px-3 text-right">{r.buy ? money(per(r.buy.rate_per_gram)) : '—'}{db && <div className="text-xs text-emerald-700">→ {money(db)}</div>}</td>
                        {canEdit && <td className="px-3 py-1"><NumInput className="h-8" value={vals[`${r.purity_id}:buy`] ?? ''} onChange={(e) => setVals({ ...vals, [`${r.purity_id}:buy`]: e.target.value })} /></td>}
                        <td className="px-3 text-xs text-slate-500">{r.sell ? `${label(r.sell.source)}${r.sell.derived_from ? ` from ${r.sell.derived_from}` : ''} · ${r.sell.scope}` : ''}</td>
                      </tr>
                    );
                  })}
                </tbody>
              </table>
            </Card>
          ))}
          {canEdit && (
            <div className="flex flex-wrap items-end gap-3">
              <Field label="Remarks" className="flex-1"><Textarea className="min-h-0" rows={1} value={remarks} onChange={(e) => setRemarks(e.target.value)} placeholder="e.g. Morning IBJA rate" /></Field>
              <Button size="lg" disabled={!entries.length} loading={m.isPending} onClick={() => m.mutate()} icon={<Save className="size-4" />}>Save {entries.length || ''} rate(s)</Button>
            </div>
          )}
        </div>
      ) : <DataTable<Hist> endpoint="/metal-rates" columns={hcols} />}
    </div>
  );
}
