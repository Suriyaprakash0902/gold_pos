import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Copy, History, Plus, Save, ShieldAlert, Trash2 } from 'lucide-react';
import { useEffect, useState } from 'react';
import { toast } from 'sonner';
import { Badge, Button, Card, Dialog, Field, Input, NumInput, PageHeader, Skeleton } from '@/components/ui';
import { del, errMsg, get, post, put } from '@/lib/api';
import { cn, dateTime } from '@/lib/format';
import { useCan } from '@/store/session';

type Role = { id: number; name: string; description: string | null; is_system: boolean; max_discount_percent: string; max_rate_override_percent: string; assignments_count: number; permissions: string[] };
type Mod = { module: string; label: string; permissions: { key: string; action: string; label: string; is_sensitive: boolean }[] };

export default function Roles() {
  const qc = useQueryClient();
  const myPerms = useCan();
  const roles = useQuery({ queryKey: ['roles'], queryFn: () => get<{ data: Role[] }>('/roles').then((r) => r.data) });
  const cat = useQuery({ queryKey: ['perm-cat'], queryFn: () => get<{ data: Mod[] }>('/permissions').then((r) => r.data), staleTime: Infinity });
  const [sel, setSel] = useState<number | 'new' | null>(null);
  const [form, setForm] = useState({ name: '', description: '', max_discount_percent: '0', max_rate_override_percent: '0' });
  const [perms, setPerms] = useState<Set<string>>(new Set());
  const [hist, setHist] = useState(false);
  const role = roles.data?.find((r) => r.id === sel);
  useEffect(() => { if (sel === null && roles.data?.length) setSel(roles.data[0].id); }, [roles.data, sel]);
  useEffect(() => {
    if (sel === 'new') { setForm({ name: '', description: '', max_discount_percent: '0', max_rate_override_percent: '0' }); setPerms(new Set()); }
    else if (role) { setForm({ name: role.name, description: role.description ?? '', max_discount_percent: role.max_discount_percent, max_rate_override_percent: role.max_rate_override_percent }); setPerms(new Set(role.permissions)); }
  }, [sel, role]);
  const refresh = () => qc.invalidateQueries({ queryKey: ['roles'] });
  const save = useMutation({ mutationFn: () => { const b = { ...form, permissions: [...perms] }; return sel === 'new' ? post<{ data: Role }>('/roles', b) : put<{ data: Role }>(`/roles/${sel}`, b); },
    onSuccess: (r) => { toast.success('Role saved – users get the change on their next action'); refresh(); setSel(r.data.id); }, onError: (e) => toast.error(errMsg(e)) });
  const dup = useMutation({ mutationFn: () => post<{ data: Role }>(`/roles/${sel}/duplicate`), onSuccess: (r) => { toast.success('Duplicated'); refresh(); setSel(r.data.id); }, onError: (e) => toast.error(errMsg(e)) });
  const remove = useMutation({ mutationFn: () => del(`/roles/${sel}`), onSuccess: () => { toast.success('Deleted'); refresh(); setSel(null); }, onError: (e) => toast.error(errMsg(e)) });
  const history = useQuery({ queryKey: ['role-hist', sel], queryFn: () => get<{ data: { id: number; actor: { name: string }; added: string[]; removed: string[]; created_at: string }[] }>(`/roles/${sel}/history`).then((r) => r.data), enabled: hist && typeof sel === 'number' });
  const toggle = (k: string) => { const s = new Set(perms); s.has(k) ? s.delete(k) : s.add(k); setPerms(s); };
  const toggleMod = (m: Mod) => { const s = new Set(perms); const all = m.permissions.every((p) => s.has(p.key)); m.permissions.forEach((p) => (all ? s.delete(p.key) : myPerms(p.key) && s.add(p.key))); setPerms(s); };

  return (
    <div className="flex h-full">
      <aside className="w-64 shrink-0 overflow-y-auto border-r border-slate-200 bg-white p-3">
        <Button size="sm" className="mb-3 w-full" onClick={() => setSel('new')} icon={<Plus className="size-4" />}>New role</Button>
        {roles.isLoading && <Skeleton className="h-40" />}
        {roles.data?.map((r) => (
          <button key={r.id} onClick={() => setSel(r.id)} className={cn('mb-1 block w-full rounded-md px-3 py-2 text-left text-sm', sel === r.id ? 'bg-emerald-50 text-emerald-900' : 'hover:bg-slate-50')}>
            <div className="font-medium">{r.name}</div><div className="text-xs text-slate-500">{r.permissions.length} permissions · {r.assignments_count} users</div>
          </button>
        ))}
      </aside>
      <div className="min-w-0 flex-1 overflow-y-auto p-4 lg:p-6">
        <PageHeader title={sel === 'new' ? 'New role' : form.name} subtitle="Tick what this role may do. You can only grant permissions you hold yourself."
          actions={<>
            {typeof sel === 'number' && <><Button variant="ghost" onClick={() => setHist(true)} icon={<History className="size-4" />}>History</Button>
              <Button variant="outline" loading={dup.isPending} onClick={() => dup.mutate()} icon={<Copy className="size-4" />}>Duplicate</Button>
              {!role?.assignments_count && <Button variant="ghost" className="text-red-600" onClick={() => remove.mutate()} icon={<Trash2 className="size-4" />}>Delete</Button>}</>}
            <Button loading={save.isPending} onClick={() => save.mutate()} icon={<Save className="size-4" />}>Save role</Button>
          </>} />
        <Card className="mb-4">
          <div className="grid gap-3 sm:grid-cols-4">
            <Field label="Role name" required><Input value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} /></Field>
            <Field label="Description"><Input value={form.description} onChange={(e) => setForm({ ...form, description: e.target.value })} /></Field>
            <Field label="Max discount without approval" hint="% of bill"><NumInput suffix="%" value={form.max_discount_percent} onChange={(e) => setForm({ ...form, max_discount_percent: e.target.value })} /></Field>
            <Field label="Max rate change without approval" hint="% from today's rate"><NumInput suffix="%" value={form.max_rate_override_percent} onChange={(e) => setForm({ ...form, max_rate_override_percent: e.target.value })} /></Field>
          </div>
        </Card>
        <div className="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
          {cat.data?.map((m) => {
            const on = m.permissions.filter((p) => perms.has(p.key)).length;
            return (
              <div key={m.module} className="card">
                <label className="flex cursor-pointer items-center justify-between border-b border-slate-100 px-3 py-2">
                  <span className="text-sm font-semibold">{m.label}</span>
                  <span className="flex items-center gap-2 text-xs text-slate-500">{on}/{m.permissions.length}<input type="checkbox" checked={on === m.permissions.length} ref={(el) => { if (el) el.indeterminate = on > 0 && on < m.permissions.length; }} onChange={() => toggleMod(m)} aria-label={`Select all ${m.label}`} /></span>
                </label>
                <div className="space-y-1 px-3 py-2">
                  {m.permissions.map((p) => {
                    const mine = myPerms(p.key);
                    return (
                      <label key={p.key} className={cn('flex items-center gap-2 text-sm', !mine && !perms.has(p.key) && 'opacity-40')} title={!mine ? 'You do not hold this permission, so you cannot grant it' : p.key}>
                        <input type="checkbox" checked={perms.has(p.key)} disabled={!mine} onChange={() => toggle(p.key)} />
                        <span className="flex-1">{p.label}</span>{p.is_sensitive && <ShieldAlert className="size-3.5 text-amber-500" aria-label="Sensitive" />}
                      </label>
                    );
                  })}
                </div>
              </div>
            );
          })}
        </div>
        <p className="mt-3 text-xs text-slate-500"><ShieldAlert className="inline size-3.5 text-amber-500" /> Sensitive – exposes costs, profit, personal data or administration.</p>
      </div>
      <Dialog open={hist} onOpenChange={setHist} title="Permission change history" size="md">
        <div className="space-y-2 text-sm">{history.data?.map((h) => (
          <div key={h.id} className="rounded border border-slate-100 p-2"><div className="text-xs text-slate-500">{h.actor?.name} · {dateTime(h.created_at)}</div>
            {h.added.map((a) => <Badge key={a} tone="emerald" className="mr-1">+ {a}</Badge>)}{h.removed.map((a) => <Badge key={a} tone="red" className="mr-1">− {a}</Badge>)}</div>
        ))}{!history.data?.length && <div className="text-slate-400">No changes recorded</div>}</div>
      </Dialog>
    </div>
  );
}
