import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Pencil, Plus } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import { Button, Card, Dialog, Field, Input, PageHeader, StatusBadge, Toggle } from '@/components/ui';
import { ThemeDot } from '@/components/ThemePicker';
import { errMsg, get, post, put } from '@/lib/api';

type L = { id?: number; name: string; code: string; invoice_prefix: string; address?: string; city?: string; state?: string; state_code?: string; pincode?: string; phone?: string; gstin?: string; theme_color?: string | null; is_active: boolean };

export default function Locations() {
  const qc = useQueryClient();
  const q = useQuery({ queryKey: ['locations'], queryFn: () => get<{ data: L[] }>('/locations').then((r) => r.data) });
  const [e, setE] = useState<L | null>(null);
  const m = useMutation({ mutationFn: (l: L) => (l.id ? put(`/locations/${l.id}`, l) : post('/locations', l)), onSuccess: () => { toast.success('Location saved'); qc.invalidateQueries({ queryKey: ['locations'] }); qc.invalidateQueries({ queryKey: ['me'] }); setE(null); }, onError: (err) => toast.error(errMsg(err)) });
  const F = (k: keyof L, label: string, hint?: string) => <Field label={label} hint={hint}><Input value={(e?.[k] as string) ?? ''} onChange={(x) => setE({ ...e!, [k]: x.target.value })} /></Field>;
  return (
    <div className="mx-auto max-w-5xl p-4 lg:p-6">
      <PageHeader title="Business Locations" subtitle="Each location has its own stock, cash registers and invoice series (per financial year)."
        actions={<Button onClick={() => setE({ name: '', code: '', invoice_prefix: '', is_active: true })} icon={<Plus className="size-4" />}>Add location</Button>} />
      <div className="grid gap-3 md:grid-cols-2">
        {q.data?.map((l) => (
          <Card key={l.id} title={<span className="flex items-center gap-2">{l.name}<StatusBadge status={l.is_active ? 'active' : 'inactive'} /></span>} actions={<Button size="xs" variant="ghost" onClick={() => setE(l)} icon={<Pencil className="size-3.5" />}>Edit</Button>}>
            <div className="text-sm text-slate-600">{l.address} {l.city} {l.pincode}</div>
            <div className="mt-1 text-xs text-slate-500">Code {l.code} · Invoice prefix <b>{l.invoice_prefix}</b> · GSTIN {l.gstin ?? '—'} · State {l.state_code ?? '—'}</div>
            <div className="mt-1 flex items-center gap-1.5 text-xs text-slate-500"><ThemeDot color={l.theme_color} />Theme {l.theme_color ?? 'default'} <span className="text-slate-400">(set by platform admin)</span></div>
          </Card>
        ))}
      </div>
      <Dialog open={!!e} onOpenChange={(o) => !o && setE(null)} size="lg" title={e?.id ? `Edit ${e.name}` : 'New location'} footer={<Button loading={m.isPending} onClick={() => e && m.mutate(e)}>Save</Button>}>
        {e && <div className="grid gap-3 sm:grid-cols-3">
          {F('name', 'Name *')}{F('code', 'Code *', 'Short code, e.g. CBE')}{F('invoice_prefix', 'Invoice prefix *', 'Max 8 letters/digits')}
          {F('gstin', 'GSTIN')}{F('state_code', 'State code', 'GST state code, e.g. 33')}{F('phone', 'Phone')}
          {F('address', 'Address')}{F('city', 'City')}{F('pincode', 'PIN code')}
          <Toggle checked={e.is_active} onChange={(v) => setE({ ...e, is_active: v })} label="Active" />
        </div>}
      </Dialog>
    </div>
  );
}
