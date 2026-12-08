import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Save, Upload } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';
import { Button, Card, Field, Input, NumInput, PageHeader, Select, Skeleton, Textarea, Toggle } from '@/components/ui';
import { errMsg, get, http, put } from '@/lib/api';
import type { Settings as S } from '@/store/session';

type T = { name: string; legal_name: string | null; gstin: string | null; pan: string | null; address: string | null; phone: string | null; email: string | null; logo_path: string | null; settings: S & { require_daily_rate?: boolean } };

export default function Settings() {
  const qc = useQueryClient();
  const q = useQuery({ queryKey: ['settings'], queryFn: () => get<{ data: T }>('/settings').then((r) => r.data) });
  const [t, setT] = useState<T | null>(null);
  const logo = useRef<HTMLInputElement>(null);
  useEffect(() => { if (q.data) setT(q.data); }, [q.data]);
  const m = useMutation({
    mutationFn: () => put('/settings', { legal_name: t!.legal_name, gstin: t!.gstin || null, pan: t!.pan || null, address: t!.address, phone: t!.phone, email: t!.email || null, settings: t!.settings }),
    onSuccess: () => { toast.success('Settings saved'); qc.invalidateQueries({ queryKey: ['me'] }); qc.invalidateQueries({ queryKey: ['settings'] }); },
    onError: (e) => toast.error(errMsg(e)),
  });
  const upload = async () => {
    const f = logo.current?.files?.[0];
    if (!f) return;
    const fd = new FormData();
    fd.append('logo', f);
    try { await http.post('/settings/logo', fd); toast.success('Logo updated'); qc.invalidateQueries({ queryKey: ['settings'] }); } catch (e) { toast.error(errMsg(e)); }
  };
  if (!t) return <div className="p-6"><Skeleton className="h-96" /></div>;
  const s = t.settings;
  const setS = (p: Partial<T['settings']>) => setT({ ...t, settings: { ...s, ...p } });
  const setInv = (p: Partial<S['invoice']>) => setS({ invoice: { ...s.invoice, ...p } });
  return (
    <div className="mx-auto max-w-4xl space-y-4 p-4 lg:p-6">
      <PageHeader title="Settings" actions={<Button loading={m.isPending} onClick={() => m.mutate()} icon={<Save className="size-4" />}>Save settings</Button>} />
      <Card title="Business">
        <div className="grid gap-3 sm:grid-cols-3">
          <Field label="Display name"><Input value={t.name} disabled /></Field>
          <Field label="Legal name"><Input value={t.legal_name ?? ''} onChange={(e) => setT({ ...t, legal_name: e.target.value })} /></Field>
          <Field label="GSTIN"><Input value={t.gstin ?? ''} onChange={(e) => setT({ ...t, gstin: e.target.value.toUpperCase() })} /></Field>
          <Field label="PAN"><Input value={t.pan ?? ''} onChange={(e) => setT({ ...t, pan: e.target.value.toUpperCase() })} /></Field>
          <Field label="Phone"><Input value={t.phone ?? ''} onChange={(e) => setT({ ...t, phone: e.target.value })} /></Field>
          <Field label="Email"><Input value={t.email ?? ''} onChange={(e) => setT({ ...t, email: e.target.value })} /></Field>
          <Field label="Registered address" className="sm:col-span-3"><Textarea value={t.address ?? ''} onChange={(e) => setT({ ...t, address: e.target.value })} /></Field>
          <div className="flex items-center gap-3 sm:col-span-3">{t.logo_path && <img src={t.logo_path} alt="Logo" className="h-12 rounded border" />}<input ref={logo} type="file" accept="image/png,image/jpeg,image/webp" className="text-sm" /><Button size="sm" variant="outline" onClick={upload} icon={<Upload className="size-4" />}>Upload logo</Button></div>
        </div>
      </Card>
      <Card title="Billing rules">
        <div className="grid gap-4 sm:grid-cols-2">
          <Field label="Round invoice total to"><Select value={s.rounding_step} onChange={(e) => setS({ rounding_step: e.target.value })}><option value="0">No rounding</option><option value="0.10">₹0.10</option><option value="0.50">₹0.50</option><option value="1">₹1</option><option value="10">₹10</option></Select></Field>
          <Field label="Old metal approval needed above ₹" hint="Exchanges above this need a manager (unless the user can approve)"><NumInput value={s.require_exchange_approval_above} onChange={(e) => setS({ require_exchange_approval_above: e.target.value })} /></Field>
          <Toggle checked={!!s.require_daily_rate} onChange={(v) => setS({ require_daily_rate: v })} label="Block billing if today's rate is not entered" />
          <Toggle checked={s.tax_inclusive} onChange={(v) => setS({ tax_inclusive: v })} label="Prices are GST-inclusive" />
          <Toggle checked={s.loyalty?.enabled} onChange={(v) => setS({ loyalty: { ...s.loyalty, enabled: v } })} label="Loyalty points" />
          {s.loyalty?.enabled && <Field label="Points per ₹1,000 (taxable)"><NumInput value={String(s.loyalty.points_per_1000)} onChange={(e) => setS({ loyalty: { ...s.loyalty, points_per_1000: Number(e.target.value) || 0 } })} /></Field>}
        </div>
      </Card>
      <Card title="Invoice">
        <div className="grid gap-4 sm:grid-cols-2">
          <Field label="Default format"><Select value={s.invoice.template} onChange={(e) => setInv({ template: e.target.value as S['invoice']['template'] })}><option value="a4">A4</option><option value="a5">A5</option><option value="thermal">80mm thermal</option></Select></Field>
          <Field label="Labels"><Select value={s.invoice.language} onChange={(e) => setInv({ language: e.target.value as S['invoice']['language'] })}><option value="en">English</option><option value="en_ta">English + Tamil</option></Select></Field>
          <Toggle checked={s.invoice.show_hallmark} onChange={(v) => setInv({ show_hallmark: v })} label="Show HUID / hallmark" />
          <Toggle checked={s.invoice.show_stone_weight} onChange={(v) => setInv({ show_stone_weight: v })} label="Show stone weight column" />
          <Field label="Footer" className="sm:col-span-2"><Input value={s.invoice.footer} onChange={(e) => setInv({ footer: e.target.value })} /></Field>
          <Field label="Terms & conditions" className="sm:col-span-2"><Textarea rows={4} value={s.invoice.terms} onChange={(e) => setInv({ terms: e.target.value })} /></Field>
        </div>
        <p className="mt-2 text-xs text-slate-500">GSTIN, invoice number, date, HSN, taxable value and tax amounts are always printed (statutory).</p>
      </Card>
    </div>
  );
}
