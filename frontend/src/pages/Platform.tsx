import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import axios from 'axios';
import { Building2, Eye, LogOut, Plus, Scale, ShieldCheck } from 'lucide-react';
import { useEffect, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { toast } from 'sonner';
import { ThemeDot, ThemePicker } from '@/components/ThemePicker';
import { applyTheme } from '@/lib/theme';
import { API_ROOT, appUrl } from '@/lib/base';
import { Badge, Button, Card, Dialog, Empty, Field, Input, NumInput, PageHeader, Select, Skeleton, Stat, StatusBadge, Tabs, Textarea } from '@/components/ui';
import { ApiError, post as tenantPost } from '@/lib/api';
import { dateTime, money, moneyShort } from '@/lib/format';
import { useSession } from '@/store/session';

const pf = axios.create({ baseURL: `${API_ROOT}/api/platform/v1`, withCredentials: true, withXSRFToken: true, headers: { Accept: 'application/json' } });
pf.interceptors.response.use((r) => r, (e) => Promise.reject(new ApiError(e.response?.data?.message ?? 'Request failed', e.response?.status ?? 0, e.response?.data?.code, e.response?.data?.errors)));
const pget = <T,>(u: string, params?: object) => pf.get<T>(u, { params }).then((r) => r.data);
const ppost = <T,>(u: string, b?: object) => pf.post<T>(u, b).then((r) => r.data);
const msg = (e: unknown) => (e instanceof Error ? e.message : 'Failed');

type Dash = { tenants: { total: number; active: number; suspended: number }; locations: number; users: number; active_users_today: number; subscriptions: { active: number; expiring_30d: number; expired: number };
  volume_today: { invoices: number; total: string }; tenant_usage: { id: number; name: string; status: string; locations: number; users: number; invoices_30d: number; sales_30d: string }[];
  failed_jobs: number; failed_logins_24h: number; recent_activity: { id: number; action: string; actor: { name: string } | null; created_at: string; reason: string | null }[]; health: { queue_pending: number; php: string } };
type Tenant = { id: number; name: string; code: string; status: string; gstin: string | null; locations_count: number; users_count: number; subscription: { ends_on: string; plan: { name: string } } | null; suspension_reason: string | null };
type Plan = { id: number; code: string; name: string; price_monthly: string; price_yearly: string; max_locations: number; max_users: number; is_active: boolean };

export default function Platform() {
  const [tab, setTab] = useState('dashboard');
  const nav = useNavigate();
  // Platform console always uses the default theme; business themes apply inside the business app.
  useEffect(() => applyTheme(null, false), []);
  const dash = useQuery({ queryKey: ['pf-dash'], queryFn: () => pget<{ data: Dash }>('/dashboard').then((r) => r.data), retry: false });
  const err = dash.error as ApiError | null;
  if (err?.status === 401) { nav('/login'); return null; }
  if (err?.code === 'mfa_setup_required' || err?.code === 'mfa_required') return <MfaGate setup={err.code === 'mfa_setup_required'} onDone={() => dash.refetch()} />;
  if (err) return <div className="p-10 text-center text-red-700">{err.message}</div>;
  return (
    <div className="min-h-full">
      <header className="flex h-14 items-center gap-3 bg-emerald-900 px-5 text-white">
        <Scale className="size-5 text-gold-400" /><span className="font-semibold">Swarna POS · Platform</span><Badge tone="gold">Super Admin</Badge><div className="flex-1" />
        <button className="flex items-center gap-1 text-sm text-emerald-100 hover:text-white" onClick={async () => { await tenantPost('/auth/logout').catch(() => null); location.href = appUrl('/login'); }}><LogOut className="size-4" />Sign out</button>
      </header>
      <div className="mx-auto max-w-7xl p-4 lg:p-6">
        <Tabs value={tab} onValueChange={setTab} tabs={[{ value: 'dashboard', label: 'Overview' }, { value: 'tenants', label: 'Businesses' }, { value: 'plans', label: 'Plans' }, { value: 'activity', label: 'Security & activity' }]} />
        {tab === 'dashboard' && (dash.isLoading || !dash.data ? <Skeleton className="h-80" /> : <Overview d={dash.data} />)}
        {tab === 'tenants' && <Tenants />}
        {tab === 'plans' && <Plans />}
        {tab === 'activity' && <Activity />}
      </div>
    </div>
  );
}

function MfaGate({ setup, onDone }: { setup: boolean; onDone: () => void }) {
  const [secret, setSecret] = useState<string | null>(null);
  const [code, setCode] = useState('');
  const start = useMutation({ mutationFn: () => ppost<{ data: { secret: string } }>('/mfa/setup'), onSuccess: (r) => setSecret(r.data.secret), onError: (e) => toast.error(msg(e)) });
  const confirm = useMutation({ mutationFn: () => ppost(setup ? '/mfa/enable' : '/mfa/verify', { code }), onSuccess: () => { toast.success('Verified'); onDone(); }, onError: (e) => toast.error(msg(e)) });
  return (
    <div className="grid min-h-full place-items-center p-6">
      <Card className="w-full max-w-md" title={<span className="flex items-center gap-2"><ShieldCheck className="size-5 text-emerald-700" />Two-factor authentication required</span>}>
        {setup && !secret ? (<><p className="mb-3 text-sm text-slate-600">Platform administrators must use an authenticator app.</p><Button loading={start.isPending} onClick={() => start.mutate()}>Set up authenticator</Button></>) : (
          <div className="space-y-3">
            {secret && <><p className="text-sm">Add this key to your authenticator app:</p><code className="block break-all rounded bg-slate-100 p-2 tracking-wider">{secret}</code></>}
            <Field label="6-digit code"><Input autoFocus inputMode="numeric" maxLength={6} value={code} onChange={(e) => setCode(e.target.value)} /></Field>
            <Button loading={confirm.isPending} onClick={() => confirm.mutate()}>Verify</Button>
          </div>
        )}
      </Card>
    </div>
  );
}

function Overview({ d }: { d: Dash }) {
  return (
    <div className="space-y-4">
      <div className="grid grid-cols-2 gap-3 md:grid-cols-4">
        <Stat tone="emerald" label="Businesses" value={d.tenants.total} hint={`${d.tenants.active} active · ${d.tenants.suspended} suspended`} />
        <Stat label="Locations / users" value={`${d.locations} / ${d.users}`} hint={`${d.active_users_today} signed in today`} />
        <Stat tone="gold" label="Subscriptions" value={d.subscriptions.active} hint={`${d.subscriptions.expiring_30d} expiring in 30 d · ${d.subscriptions.expired} expired`} />
        <Stat label="Platform sales today" value={moneyShort(d.volume_today.total)} hint={`${d.volume_today.invoices} invoices`} />
        <Stat tone={d.failed_jobs ? 'red' : 'default'} label="Failed jobs" value={d.failed_jobs} hint={`Queue pending ${d.health.queue_pending}`} />
        <Stat tone={d.failed_logins_24h > 20 ? 'red' : 'default'} label="Failed logins (24 h)" value={d.failed_logins_24h} />
        <Stat label="Health" value="OK" hint={`PHP ${d.health.php}`} />
      </div>
      <div className="grid gap-4 lg:grid-cols-3">
        <Card title="Usage by business (30 days)" className="lg:col-span-2" bodyClass="p-0">
          <table className="w-full text-sm"><thead className="bg-slate-50 text-xs uppercase text-slate-500"><tr><th className="px-3 py-2 text-left">Business</th><th className="text-right">Locations</th><th className="text-right">Users</th><th className="text-right">Invoices</th><th className="px-3 text-right">Sales</th></tr></thead>
            <tbody className="divide-y divide-slate-100">{d.tenant_usage.map((t) => <tr key={t.id}><td className="px-3 py-1.5">{t.name} <StatusBadge status={t.status} /></td><td className="num text-right">{t.locations}</td><td className="num text-right">{t.users}</td><td className="num text-right">{t.invoices_30d}</td><td className="num px-3 text-right">{money(t.sales_30d)}</td></tr>)}</tbody></table>
        </Card>
        <Card title="Recent platform actions">{d.recent_activity.map((a) => <div key={a.id} className="border-b border-slate-50 py-1.5 text-sm"><code className="text-xs">{a.action}</code><div className="text-xs text-slate-500">{a.actor?.name} · {dateTime(a.created_at)}</div></div>)}{!d.recent_activity.length && <Empty title="No activity" />}</Card>
      </div>
    </div>
  );
}

function Tenants() {
  const qc = useQueryClient();
  const [q, setQ] = useState('');
  const [creating, setCreating] = useState(false);
  const [sel, setSel] = useState<Tenant | null>(null);
  const list = useQuery({ queryKey: ['pf-tenants', q], queryFn: () => pget<{ data: Tenant[] }>('/tenants', { q, per_page: 100 }).then((r) => r.data) });
  return (
    <>
      <PageHeader title="Businesses" actions={<><Input className="w-56" placeholder="Search" value={q} onChange={(e) => setQ(e.target.value)} /><Button onClick={() => setCreating(true)} icon={<Plus className="size-4" />}>Onboard business</Button></>} />
      <div className="card divide-y divide-slate-100">
        {list.data?.map((t) => (
          <button key={t.id} onClick={() => setSel(t)} className="flex w-full items-center gap-3 px-4 py-3 text-left hover:bg-slate-50">
            <Building2 className="size-5 text-slate-400" />
            <div className="flex-1"><div className="font-medium">{t.name} <span className="text-xs text-slate-400">{t.code}</span></div><div className="text-xs text-slate-500">{t.locations_count} locations · {t.users_count} users · {t.subscription ? `${t.subscription.plan?.name} until ${t.subscription.ends_on}` : 'no subscription'}</div></div>
            <StatusBadge status={t.status} />
          </button>
        ))}
        {list.isLoading && <Skeleton className="m-4 h-20" />}
      </div>
      <CreateTenant open={creating} onClose={() => setCreating(false)} onDone={() => qc.invalidateQueries({ queryKey: ['pf-tenants'] })} />
      <TenantDetail t={sel} onClose={() => setSel(null)} />
    </>
  );
}

function CreateTenant({ open, onClose, onDone }: { open: boolean; onClose: () => void; onDone: () => void }) {
  const plans = useQuery({ queryKey: ['pf-plans'], queryFn: () => pget<{ data: Plan[] }>('/plans').then((r) => r.data), enabled: open });
  const [f, setF] = useState({ name: '', code: '', gstin: '', phone: '', email: '', plan_id: '', ends_on: '', location: { name: 'Main Showroom', code: 'MAIN', invoice_prefix: '', state_code: '33', city: '', theme_color: null as string | null }, admin: { name: '', email: '', password: '' } });
  const m = useMutation({ mutationFn: () => ppost('/tenants', { ...f, gstin: f.gstin || undefined }), onSuccess: () => { toast.success('Business created with default roles, metals, purities and categories'); onDone(); onClose(); }, onError: (e) => toast.error(msg(e)) });
  return (
    <Dialog open={open} onOpenChange={(o) => !o && onClose()} size="lg" title="Onboard a business" footer={<Button loading={m.isPending} onClick={() => m.mutate()}>Create business</Button>}>
      <div className="grid gap-3 sm:grid-cols-3">
        <Field label="Business name" required><Input value={f.name} onChange={(e) => setF({ ...f, name: e.target.value })} /></Field>
        <Field label="Code" required hint="Unique, no spaces"><Input value={f.code} onChange={(e) => setF({ ...f, code: e.target.value })} /></Field>
        <Field label="GSTIN"><Input value={f.gstin} onChange={(e) => setF({ ...f, gstin: e.target.value.toUpperCase() })} /></Field>
        <Field label="Plan" required><Select value={f.plan_id} onChange={(e) => setF({ ...f, plan_id: e.target.value })} placeholder="Select">{plans.data?.map((p) => <option key={p.id} value={p.id}>{p.name} ({p.max_locations} loc / {p.max_users} users)</option>)}</Select></Field>
        <Field label="Subscription ends" required><Input type="date" value={f.ends_on} onChange={(e) => setF({ ...f, ends_on: e.target.value })} /></Field>
        <Field label="Phone"><Input value={f.phone} onChange={(e) => setF({ ...f, phone: e.target.value })} /></Field>
        <div className="sm:col-span-3 mt-2 text-xs font-semibold uppercase text-slate-500">First location</div>
        <Field label="Name" required><Input value={f.location.name} onChange={(e) => setF({ ...f, location: { ...f.location, name: e.target.value } })} /></Field>
        <Field label="Invoice prefix" required><Input value={f.location.invoice_prefix} onChange={(e) => setF({ ...f, location: { ...f.location, invoice_prefix: e.target.value.toUpperCase() } })} /></Field>
        <Field label="State code"><Input value={f.location.state_code} onChange={(e) => setF({ ...f, location: { ...f.location, state_code: e.target.value } })} /></Field>
        <div className="sm:col-span-3"><Field label="Theme colour" hint="The business admin and staff at this location see the app in this colour"><ThemePicker value={f.location.theme_color} onChange={(c) => setF({ ...f, location: { ...f.location, theme_color: c } })} /></Field></div>
        <div className="sm:col-span-3 mt-2 text-xs font-semibold uppercase text-slate-500">Business admin</div>
        <Field label="Name" required><Input value={f.admin.name} onChange={(e) => setF({ ...f, admin: { ...f.admin, name: e.target.value } })} /></Field>
        <Field label="Email" required><Input value={f.admin.email} onChange={(e) => setF({ ...f, admin: { ...f.admin, email: e.target.value } })} /></Field>
        <Field label="Temporary password" required><Input type="password" autoComplete="new-password" value={f.admin.password} onChange={(e) => setF({ ...f, admin: { ...f.admin, password: e.target.value } })} /></Field>
      </div>
    </Dialog>
  );
}

function TenantDetail({ t, onClose }: { t: Tenant | null; onClose: () => void }) {
  const qc = useQueryClient();
  const nav = useNavigate();
  const setSupport = useSession((s) => s.setSupport);
  const [reason, setReason] = useState('');
  const [minutes, setMinutes] = useState('30');
  const [sub, setSub] = useState({ plan_id: '', starts_on: '', ends_on: '' });
  const [loc, setLoc] = useState({ name: '', code: '', invoice_prefix: '', state_code: '', theme_color: null as string | null });
  const [themeFor, setThemeFor] = useState<number | null>(null);
  const d = useQuery({ queryKey: ['pf-tenant', t?.id], queryFn: () => pget<{ data: Tenant & { users: { id: number; name: string; email: string; status: string; last_login_at: string }[]; locations: { id: number; name: string; code: string; theme_color: string | null }[] } }>(`/tenants/${t!.id}`).then((r) => r.data), enabled: !!t });
  const plans = useQuery({ queryKey: ['pf-plans'], queryFn: () => pget<{ data: Plan[] }>('/plans').then((r) => r.data), enabled: !!t });
  const done = (m: string) => () => { toast.success(m); qc.invalidateQueries({ queryKey: ['pf-tenants'] }); qc.invalidateQueries({ queryKey: ['pf-tenant'] }); };
  const status = useMutation({ mutationFn: (s: string) => ppost(`/tenants/${t!.id}/status`, { status: s, reason }), onSuccess: done('Status changed'), onError: (e) => toast.error(msg(e)) });
  const renew = useMutation({ mutationFn: () => ppost(`/tenants/${t!.id}/subscriptions`, sub), onSuccess: done('Subscription saved'), onError: (e) => toast.error(msg(e)) });
  const addLoc = useMutation({ mutationFn: () => ppost(`/tenants/${t!.id}/locations`, loc), onSuccess: () => { done('Location added')(); setLoc({ name: '', code: '', invoice_prefix: '', state_code: '', theme_color: null }); }, onError: (e) => toast.error(msg(e)) });
  const setTheme = useMutation({ mutationFn: (v: { id: number; theme_color: string | null }) => pf.put(`/tenants/${t!.id}/locations/${v.id}/theme`, { theme_color: v.theme_color }),
    onSuccess: done('Theme updated'), onError: (e) => toast.error(msg(e)) });
  const support = useMutation({ mutationFn: () => ppost<{ data: { id: number } }>(`/tenants/${t!.id}/support`, { reason, minutes: Number(minutes) }),
    onSuccess: (r) => { setSupport(r.data.id); qc.clear(); nav('/'); }, onError: (e) => toast.error(msg(e)) });
  return (
    <Dialog open={!!t} onOpenChange={(o) => !o && onClose()} size="xl" title={<span className="flex items-center gap-2">{t?.name}<StatusBadge status={t?.status} /></span>} description={t?.suspension_reason ?? undefined}>
      <div className="grid gap-4 md:grid-cols-2">
        <Card title="Status & support access">
          <Field label="Reason (required, audited)"><Textarea value={reason} onChange={(e) => setReason(e.target.value)} /></Field>
          <div className="mt-2 flex flex-wrap gap-2">
            {t?.status === 'active' ? <Button variant="danger" size="sm" disabled={reason.length < 3} loading={status.isPending} onClick={() => status.mutate('suspended')}>Suspend</Button>
              : <Button size="sm" disabled={reason.length < 3} loading={status.isPending} onClick={() => status.mutate('active')}>Reactivate</Button>}
            <Select className="h-8 w-28" value={minutes} onChange={(e) => setMinutes(e.target.value)}>{['15', '30', '60', '120'].map((m) => <option key={m} value={m}>{m} min</option>)}</Select>
            <Button size="sm" variant="outline" disabled={reason.length < 10} loading={support.isPending} onClick={() => support.mutate()} icon={<Eye className="size-4" />}>Open read-only support session</Button>
          </div>
          <p className="mt-2 text-xs text-slate-500">Support sessions are read-only, time-limited, shown with a red banner and logged in the business's own audit log.</p>
        </Card>
        <Card title="Subscription">
          <div className="grid grid-cols-3 gap-2">
            <Select value={sub.plan_id} onChange={(e) => setSub({ ...sub, plan_id: e.target.value })} placeholder="Plan">{plans.data?.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}</Select>
            <Input type="date" value={sub.starts_on} onChange={(e) => setSub({ ...sub, starts_on: e.target.value })} /><Input type="date" value={sub.ends_on} onChange={(e) => setSub({ ...sub, ends_on: e.target.value })} />
          </div>
          <Button size="sm" className="mt-2" loading={renew.isPending} onClick={() => renew.mutate()}>Save subscription</Button>
        </Card>
        <Card title={`Locations (${d.data?.locations?.length ?? 0})`}>
          {d.data?.locations?.map((l) => (
            <div key={l.id} className="border-b border-slate-50 py-1 text-sm">
              <div className="flex items-center gap-2"><ThemeDot color={l.theme_color} />{l.name} <span className="text-xs text-slate-400">{l.code}</span>
                <button type="button" className="ml-auto text-xs text-emerald-700 hover:underline" onClick={() => setThemeFor(themeFor === l.id ? null : l.id)}>{themeFor === l.id ? 'Close' : 'Theme'}</button></div>
              {themeFor === l.id && <div className="mt-1.5"><ThemePicker compact value={l.theme_color} onChange={(c) => setTheme.mutate({ id: l.id, theme_color: c })} /></div>}
            </div>
          ))}
          <div className="mt-2 grid grid-cols-4 gap-2"><Input placeholder="Name" value={loc.name} onChange={(e) => setLoc({ ...loc, name: e.target.value })} /><Input placeholder="Code" value={loc.code} onChange={(e) => setLoc({ ...loc, code: e.target.value })} />
            <Input placeholder="Prefix" value={loc.invoice_prefix} onChange={(e) => setLoc({ ...loc, invoice_prefix: e.target.value.toUpperCase() })} /><Button size="sm" loading={addLoc.isPending} onClick={() => addLoc.mutate()}>Add</Button></div>
          <div className="mt-2 flex items-center gap-2 text-xs text-slate-500">New location theme <ThemePicker compact value={loc.theme_color} onChange={(c) => setLoc({ ...loc, theme_color: c })} /></div>
        </Card>
        <Card title={`Users (${d.data?.users?.length ?? 0})`}>
          {d.data?.users?.map((u) => <div key={u.id} className="flex justify-between text-sm"><span>{u.name} <span className="text-xs text-slate-400">{u.email}</span></span><StatusBadge status={u.status} /></div>)}
        </Card>
      </div>
    </Dialog>
  );
}

function Plans() {
  const qc = useQueryClient();
  const list = useQuery({ queryKey: ['pf-plans'], queryFn: () => pget<{ data: Plan[] }>('/plans').then((r) => r.data) });
  const [e, setE] = useState<Partial<Plan> | null>(null);
  const m = useMutation({ mutationFn: async () => { if (e?.id) await pf.put(`/plans/${e.id}`, e); else await pf.post('/plans', e ?? {}); }, onSuccess: () => { toast.success('Plan saved'); qc.invalidateQueries({ queryKey: ['pf-plans'] }); setE(null); }, onError: (err) => toast.error(msg(err)) });
  return (
    <>
      <PageHeader title="Subscription plans" actions={<Button onClick={() => setE({ is_active: true, max_locations: 1, max_users: 5 })} icon={<Plus className="size-4" />}>New plan</Button>} />
      <div className="grid gap-3 md:grid-cols-3">{list.data?.map((p) => (
        <Card key={p.id} title={p.name} actions={<Button size="xs" variant="ghost" onClick={() => setE(p)}>Edit</Button>}>
          <div className="num text-2xl font-semibold">{money(p.price_yearly)}<span className="text-sm font-normal text-slate-500"> / year</span></div>
          <div className="text-sm text-slate-600">{p.max_locations} locations · {p.max_users} users</div>
        </Card>
      ))}</div>
      <Dialog open={!!e} onOpenChange={(o) => !o && setE(null)} size="sm" title="Plan" footer={<Button loading={m.isPending} onClick={() => m.mutate()}>Save</Button>}>
        {e && <div className="grid gap-3">
          <Field label="Code"><Input value={e.code ?? ''} onChange={(x) => setE({ ...e, code: x.target.value })} /></Field>
          <Field label="Name"><Input value={e.name ?? ''} onChange={(x) => setE({ ...e, name: x.target.value })} /></Field>
          <div className="grid grid-cols-2 gap-2"><Field label="Monthly ₹"><NumInput value={e.price_monthly ?? ''} onChange={(x) => setE({ ...e, price_monthly: x.target.value })} /></Field><Field label="Yearly ₹"><NumInput value={e.price_yearly ?? ''} onChange={(x) => setE({ ...e, price_yearly: x.target.value })} /></Field></div>
          <div className="grid grid-cols-2 gap-2"><Field label="Max locations"><NumInput value={String(e.max_locations ?? '')} onChange={(x) => setE({ ...e, max_locations: Number(x.target.value) })} /></Field><Field label="Max users"><NumInput value={String(e.max_users ?? '')} onChange={(x) => setE({ ...e, max_users: Number(x.target.value) })} /></Field></div>
        </div>}
      </Dialog>
    </>
  );
}

function Activity() {
  const logins = useQuery({ queryKey: ['pf-logins'], queryFn: () => pget<{ data: { id: number; email: string; event: string; ip_address: string; created_at: string }[] }>('/login-activity', { per_page: 50 }).then((r) => r.data) });
  const audits = useQuery({ queryKey: ['pf-audits'], queryFn: () => pget<{ data: { id: number; tenant_id: number | null; action: string; actor: { name: string } | null; reason: string | null; created_at: string }[] }>('/audit-logs', { per_page: 50 }).then((r) => r.data) });
  const jobs = useQuery({ queryKey: ['pf-jobs'], queryFn: () => pget<{ data: { id: number; queue: string; failed_at: string; exception: string }[] }>('/failed-jobs').then((r) => r.data) });
  return (
    <div className="grid gap-4 lg:grid-cols-2">
      <Card title="Login activity" bodyClass="p-0 max-h-96 overflow-y-auto">{logins.data?.map((l) => <div key={l.id} className="flex justify-between border-b border-slate-50 px-3 py-1.5 text-sm"><span>{l.email} <Badge tone={l.event === 'login_failed' ? 'red' : 'emerald'}>{l.event}</Badge></span><span className="text-xs text-slate-500">{l.ip_address} · {dateTime(l.created_at)}</span></div>)}</Card>
      <Card title="Audit log (all businesses)" bodyClass="p-0 max-h-96 overflow-y-auto">{audits.data?.map((a) => <div key={a.id} className="border-b border-slate-50 px-3 py-1.5 text-sm"><code className="text-xs">{a.action}</code> <span className="text-xs text-slate-500">tenant {a.tenant_id ?? 'platform'} · {a.actor?.name} · {dateTime(a.created_at)}</span>{a.reason && <div className="text-xs">“{a.reason}”</div>}</div>)}</Card>
      <Card title="Failed jobs" className="lg:col-span-2">{jobs.data?.length ? jobs.data.map((j) => <div key={j.id} className="border-b border-slate-50 py-1 text-xs"><b>{j.queue}</b> {dateTime(j.failed_at)} – {j.exception}</div>) : <Empty title="No failed jobs" />}</Card>
    </div>
  );
}
