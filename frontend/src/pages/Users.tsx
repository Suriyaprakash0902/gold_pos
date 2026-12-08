import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { KeyRound, Plus, Trash2 } from 'lucide-react';
import { useEffect, useState } from 'react';
import { toast } from 'sonner';
import { DataTable, type Col } from '@/components/DataTable';
import { useDebounced } from '@/components/SearchSelect';
import { Badge, Button, Dialog, Field, Input, PageHeader, Select, StatusBadge } from '@/components/ui';
import { errMsg, get, post, put } from '@/lib/api';
import { dateTime } from '@/lib/format';
import { useSession } from '@/store/session';

type U = { id: number; name: string; email: string; phone: string | null; status: string; last_login_at: string | null; locations: { id: number; name: string }[]; roles: { role_id: number; role: string; location_id: number | null; location: string | null }[] };
type Role = { id: number; name: string };

export default function Users() {
  const [q, setQ] = useState('');
  const dq = useDebounced(q);
  const [edit, setEdit] = useState<U | 'new' | null>(null);
  const [pw, setPw] = useState<U | null>(null);
  const meId = useSession((s) => s.me?.user.id);
  const cols: Col<U>[] = [
    { header: 'User', sortKey: 'name', cell: ({ row: { original: r } }) => <div className="font-medium">{r.name}{r.id === meId && <Badge className="ml-1">you</Badge>}<div className="text-xs text-slate-500">{r.email}</div></div> },
    { header: 'Roles', cell: ({ row: { original: r } }) => <div className="flex flex-wrap gap-1">{r.roles.map((x, i) => <Badge key={i} tone="emerald">{x.role}{x.location && ` @ ${x.location}`}</Badge>)}</div> },
    { header: 'Locations', cell: ({ row: { original: r } }) => <span className="text-xs">{r.locations.map((l) => l.name).join(', ')}</span> },
    { header: 'Last login', cell: ({ row: { original: r } }) => <span className="text-xs">{dateTime(r.last_login_at)}</span> },
    { header: 'Status', cell: ({ row: { original: r } }) => <StatusBadge status={r.status} /> },
    { header: '', id: 'a', cell: ({ row: { original: r } }) => r.id !== meId && <Button size="xs" variant="ghost" onClick={(e) => { e.stopPropagation(); setPw(r); }} icon={<KeyRound className="size-3.5" />}>Reset</Button> },
  ];
  return (
    <div className="p-4 lg:p-6">
      <PageHeader title="Users" subtitle="You can only grant roles and locations within your own access." actions={<Button onClick={() => setEdit('new')} icon={<Plus className="size-4" />}>New user</Button>} />
      <DataTable<U> endpoint="/users" columns={cols} defaultSort="name" params={{ q: dq }} onRowClick={(u) => u.id !== meId ? setEdit(u) : toast.info('You cannot change your own access.')}
        toolbar={<Input className="w-64" placeholder="Search name / email" value={q} onChange={(e) => setQ(e.target.value)} />} />
      <UserDialog u={edit} onClose={() => setEdit(null)} />
      <ResetDialog u={pw} onClose={() => setPw(null)} />
    </div>
  );
}

function UserDialog({ u, onClose }: { u: U | 'new' | null; onClose: () => void }) {
  const me = useSession((s) => s.me);
  const qc = useQueryClient();
  const roles = useQuery({ queryKey: ['roles-list'], queryFn: () => get<{ data: Role[] }>('/roles').then((r) => r.data) });
  const isNew = u === 'new';
  const [f, setF] = useState({ name: '', email: '', phone: '', password: '', status: 'active' });
  const [locs, setLocs] = useState<number[]>([]);
  const [ras, setRas] = useState<{ role_id: number | ''; location_id: number | null }[]>([]);
  useEffect(() => {
    if (!u) return;
    if (u === 'new') { setF({ name: '', email: '', phone: '', password: '', status: 'active' }); setLocs(me?.current_location_id ? [me.current_location_id] : []); setRas([{ role_id: '', location_id: null }]); }
    else { setF({ name: u.name, email: u.email, phone: u.phone ?? '', password: '', status: u.status }); setLocs(u.locations.map((l) => l.id)); setRas(u.roles.map((r) => ({ role_id: r.role_id, location_id: r.location_id }))); }
  }, [u]); // eslint-disable-line react-hooks/exhaustive-deps
  const body = { ...f, phone: f.phone || null, location_ids: locs, roles: ras.filter((r) => r.role_id) };
  const m = useMutation({ mutationFn: () => (isNew ? post('/users', body) : put(`/users/${(u as U).id}`, body)), onSuccess: () => { toast.success('Saved – access updated immediately'); qc.invalidateQueries({ queryKey: ['table'] }); onClose(); }, onError: (e) => toast.error(errMsg(e)) });
  return (
    <Dialog open={!!u} onOpenChange={(o) => !o && onClose()} size="lg" title={isNew ? 'New staff user' : `Edit ${f.name}`} footer={<Button loading={m.isPending} disabled={!locs.length || !ras.some((r) => r.role_id)} onClick={() => m.mutate()}>Save</Button>}>
      <div className="grid gap-3 sm:grid-cols-2">
        <Field label="Name" required><Input value={f.name} onChange={(e) => setF({ ...f, name: e.target.value })} /></Field>
        <Field label="Email (login)" required><Input type="email" disabled={!isNew} value={f.email} onChange={(e) => setF({ ...f, email: e.target.value })} /></Field>
        <Field label="Mobile"><Input value={f.phone} onChange={(e) => setF({ ...f, phone: e.target.value })} /></Field>
        {isNew ? <Field label="Password" required hint="10+ chars, upper & lower case, number"><Input type="password" value={f.password} onChange={(e) => setF({ ...f, password: e.target.value })} autoComplete="new-password" /></Field>
          : <Field label="Status"><Select value={f.status} onChange={(e) => setF({ ...f, status: e.target.value })}><option value="active">Active</option><option value="suspended">Suspended (signs out now)</option><option value="inactive">Inactive</option></Select></Field>}
      </div>
      <div className="mt-4"><div className="label">Locations</div>
        <div className="flex flex-wrap gap-2">{me?.locations?.map((l) => <label key={l.id} className="flex items-center gap-1.5 rounded border border-slate-200 px-2 py-1 text-sm"><input type="checkbox" checked={locs.includes(l.id)} onChange={(e) => setLocs(e.target.checked ? [...locs, l.id] : locs.filter((x) => x !== l.id))} />{l.name}</label>)}</div>
      </div>
      <div className="mt-4"><div className="label">Roles</div>
        <div className="space-y-2">{ras.map((r, i) => (
          <div key={i} className="flex gap-2">
            <Select value={r.role_id} onChange={(e) => setRas(ras.map((x, j) => (j === i ? { ...x, role_id: Number(e.target.value) || '' } : x)))} placeholder="Select role">{roles.data?.map((ro) => <option key={ro.id} value={ro.id}>{ro.name}</option>)}</Select>
            <Select className="w-56" value={r.location_id ?? ''} onChange={(e) => setRas(ras.map((x, j) => (j === i ? { ...x, location_id: Number(e.target.value) || null } : x)))}><option value="">At all selected locations</option>{me?.locations?.filter((l) => locs.includes(l.id)).map((l) => <option key={l.id} value={l.id}>Only at {l.name}</option>)}</Select>
            <Button variant="ghost" size="sm" onClick={() => setRas(ras.filter((_, j) => j !== i))} aria-label="Remove role"><Trash2 className="size-4" /></Button>
          </div>
        ))}<Button size="xs" variant="outline" onClick={() => setRas([...ras, { role_id: '', location_id: null }])}>+ Add role</Button></div>
      </div>
    </Dialog>
  );
}

function ResetDialog({ u, onClose }: { u: U | null; onClose: () => void }) {
  const [p, setP] = useState('');
  const m = useMutation({ mutationFn: () => post<{ message: string }>(`/users/${u!.id}/password`, { password: p }), onSuccess: (r) => { toast.success(r.message); setP(''); onClose(); }, onError: (e) => toast.error(errMsg(e)) });
  return (
    <Dialog open={!!u} onOpenChange={(o) => !o && onClose()} size="sm" title={`Reset password – ${u?.name}`} footer={<Button loading={m.isPending} onClick={() => m.mutate()}>Reset & sign out user</Button>}>
      <Field label="New password" hint="10+ chars, upper & lower case, number"><Input type="password" value={p} onChange={(e) => setP(e.target.value)} autoComplete="new-password" /></Field>
    </Dialog>
  );
}
