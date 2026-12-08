import * as DM from '@radix-ui/react-dropdown-menu';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import {
  BarChart3, Bell, Boxes, Building2, ClipboardCheck, Coins, FileText, Gem, Landmark, LayoutDashboard, LogOut, Menu,
  Receipt, RefreshCcw, ScrollText, Settings, ShieldCheck, ShoppingBag, ShoppingCart, Tags, Truck, UserCog, Users, Wallet, X, Zap, Scale, KeyRound, Eye,
} from 'lucide-react';
import { Suspense, useState, type ReactNode } from 'react';
import { NavLink, Outlet, useNavigate } from 'react-router-dom';
import { toast } from 'sonner';
import { get, post } from '@/lib/api';
import { useApprovalCounts, useRates } from '@/lib/hooks';
import { ago, cn, money } from '@/lib/format';
import { useCan, useCurrentLocation, useSession } from '@/store/session';
import { Skeleton } from '../ui';

type Nav = { to: string; label: string; icon: ReactNode; perms?: string[]; badge?: 'approvals' };
const groups: { title: string; items: Nav[] }[] = [
  { title: '', items: [{ to: '/', label: 'Dashboard', icon: <LayoutDashboard />, perms: ['dashboard.view'] }] },
  { title: 'Billing', items: [
    { to: '/pos', label: 'POS', icon: <ShoppingCart />, perms: ['sales.create'] },
    { to: '/quick-sale', label: 'Quick Sale', icon: <Zap />, perms: ['sales.quick_sale'] },
    { to: '/sales', label: 'Sales', icon: <Receipt />, perms: ['sales.view'] },
    { to: '/exchange', label: 'Old Gold / Silver', icon: <RefreshCcw />, perms: ['exchange.view', 'exchange.create'] },
    { to: '/approvals', label: 'Approvals', icon: <ClipboardCheck />, badge: 'approvals' },
  ] },
  { title: 'Stock', items: [
    { to: '/products', label: 'Products', icon: <Gem />, perms: ['products.view'] },
    { to: '/inventory', label: 'Inventory', icon: <Boxes />, perms: ['inventory.view'] },
    { to: '/transfers', label: 'Stock Transfers', icon: <Truck />, perms: ['inventory.transfer', 'inventory.view'] },
    { to: '/purchases', label: 'Purchases', icon: <ShoppingBag />, perms: ['purchases.view'] },
    { to: '/rates', label: 'Daily Metal Rates', icon: <Coins />, perms: ['metal_rates.view'] },
    { to: '/masters', label: 'Categories & Purities', icon: <Tags />, perms: ['categories.manage', 'purities.manage'] },
  ] },
  { title: 'Parties & Money', items: [
    { to: '/customers', label: 'Customers', icon: <Users />, perms: ['customers.view', 'customers.manage'] },
    { to: '/suppliers', label: 'Suppliers', icon: <Building2 />, perms: ['suppliers.view', 'suppliers.manage'] },
    { to: '/cash-register', label: 'Cash Register', icon: <Landmark />, perms: ['cash_register.use', 'cash_register.view_all'] },
    { to: '/payments', label: 'Payments', icon: <Wallet />, perms: ['payments.view'] },
    { to: '/expenses', label: 'Expenses', icon: <FileText />, perms: ['expenses.view', 'expenses.manage'] },
  ] },
  { title: 'Insights', items: [{ to: '/reports', label: 'Reports', icon: <BarChart3 />, perms: ['reports.sales', 'reports.purchases', 'reports.inventory', 'reports.profit', 'reports.tax', 'reports.exchange'] }] },
  { title: 'Administration', items: [
    { to: '/users', label: 'Users', icon: <UserCog />, perms: ['users.manage'] },
    { to: '/roles', label: 'Roles & Permissions', icon: <ShieldCheck />, perms: ['roles.manage'] },
    { to: '/locations', label: 'Business Locations', icon: <Building2 />, perms: ['locations.manage'] },
    { to: '/audit-logs', label: 'Audit Logs', icon: <ScrollText />, perms: ['audit_logs.view'] },
    { to: '/settings', label: 'Settings', icon: <Settings />, perms: ['settings.manage'] },
  ] },
];

function Sidebar({ onNavigate }: { onNavigate?: () => void }) {
  const can = useCan();
  const counts = useApprovalCounts();
  const me = useSession((s) => s.me);
  return (
    <nav className="flex h-full flex-col">
      <div className="flex items-center gap-2 px-4 py-4">
        <div className="grid size-8 place-items-center rounded-lg bg-emerald-800 text-gold-400"><Scale className="size-4" /></div>
        <div className="leading-tight">
          <div className="text-sm font-semibold text-white">Swarna POS</div>
          <div className="max-w-40 truncate text-[11px] text-emerald-200/70">{me?.tenant?.name}</div>
        </div>
      </div>
      <div className="flex-1 space-y-4 overflow-y-auto px-2 pb-4">
        {groups.map((g) => {
          const items = g.items.filter((i) => !i.perms || can(...i.perms));
          if (!items.length) return null;
          return (
            <div key={g.title}>
              {g.title && <div className="px-2 pb-1 text-[10px] font-semibold uppercase tracking-wider text-emerald-200/50">{g.title}</div>}
              {items.map((i) => {
                const badge = i.badge === 'approvals' ? (counts.data?.inbox ?? 0) + (counts.data?.ready_to_use ?? 0) : 0;
                return (
                  <NavLink key={i.to} to={i.to} end={i.to === '/'} onClick={onNavigate}
                    className={({ isActive }) => cn('group flex items-center gap-2.5 rounded-md px-2 py-1.5 text-sm transition [&_svg]:size-4',
                      isActive ? 'bg-emerald-700/60 text-white [&_svg]:text-gold-400' : 'text-emerald-50/80 hover:bg-emerald-800/60 hover:text-white')}>
                    {i.icon}<span className="flex-1">{i.label}</span>
                    {badge > 0 && <span className="rounded-full bg-gold-500 px-1.5 text-[10px] font-bold text-white">{badge}</span>}
                  </NavLink>
                );
              })}
            </div>
          );
        })}
      </div>
    </nav>
  );
}

function RatesTicker() {
  const rates = useRates();
  const show = (rates.data ?? []).filter((r) => r.sell && (r.is_reference || ['22K', '18K', '925'].includes(r.label))).slice(0, 4);
  if (rates.isLoading) return <Skeleton className="h-6 w-64" />;
  const stale = (rates.data ?? []).some((r) => r.is_reference && r.sell && !r.sell.is_current);
  return (
    <NavLink to="/rates" className="hidden items-center gap-3 rounded-md px-2 py-1 text-xs hover:bg-slate-100 lg:flex" title="Today's selling rates (per gram)">
      {stale && <span className="rounded bg-red-50 px-1.5 py-0.5 font-medium text-red-700">Rates not updated today</span>}
      {show.map((r) => (
        <span key={r.purity_id} className="num whitespace-nowrap">
          <span className={cn('font-semibold', r.metal_code === 'gold' ? 'text-gold-600' : 'text-silver-600')}>{r.label}</span> {money(r.sell?.rate_per_gram)}
        </span>
      ))}
    </NavLink>
  );
}

function LocationSwitcher() {
  const me = useSession((s) => s.me);
  const setLocation = useSession((s) => s.setLocation);
  const current = useCurrentLocation();
  const qc = useQueryClient();
  const locs = me?.locations ?? [];
  if (locs.length <= 1) return <span className="rounded-md bg-slate-100 px-2.5 py-1 text-sm font-medium text-slate-700">{current?.name}</span>;
  return (
    <select aria-label="Location" value={current?.id ?? ''} className="input h-8 w-auto py-0 font-medium"
      onChange={async (e) => {
        const id = Number(e.target.value);
        setLocation(id);
        try { await post('/locations/switch', { location_id: id }); } catch { /* server re-validates every request */ }
        qc.invalidateQueries();
        toast.success(`Switched to ${locs.find((l) => l.id === id)?.name}`);
      }}>
      {locs.map((l) => <option key={l.id} value={l.id}>{l.name}</option>)}
    </select>
  );
}

function ApprovalsBell() {
  const c = useApprovalCounts();
  const inbox = c.data?.inbox ?? 0;
  const ready = c.data?.ready_to_use ?? 0;
  return (
    <NavLink to="/approvals" title={`${inbox} waiting for you · ${ready} approved for you`} aria-label="Approvals"
      className={cn('relative flex items-center gap-1.5 rounded-md px-2 py-1.5 text-sm', inbox ? 'bg-amber-50 text-amber-800 hover:bg-amber-100' : 'text-slate-500 hover:bg-slate-100')}>
      <ClipboardCheck className="size-5" />
      {inbox > 0 && <span className="font-semibold">{inbox}</span>}
      {ready > 0 && <span className="absolute -right-0.5 -top-0.5 size-2.5 rounded-full bg-emerald-500 ring-2 ring-white" />}
    </NavLink>
  );
}

type Notif = { id: number; title: string; body: string | null; link: string | null; read_at: string | null; created_at: string };
function Notifications() {
  const counts = useApprovalCounts();
  const nav = useNavigate();
  const qc = useQueryClient();
  const [open, setOpen] = useState(false);
  const list = useQuery({ queryKey: ['notifications'], queryFn: () => get<{ data: Notif[] }>('/notifications', { per_page: 15 }).then((r) => r.data), enabled: open });
  const unread = counts.data?.unread_notifications ?? 0;
  return (
    <DM.Root open={open} onOpenChange={setOpen}>
      <DM.Trigger className="relative rounded-md p-2 text-slate-500 hover:bg-slate-100" aria-label="Notifications">
        <Bell className="size-5" />
        {unread > 0 && <span className="absolute right-1 top-1 grid min-w-4 place-items-center rounded-full bg-red-500 px-1 text-[10px] font-bold text-white">{unread}</span>}
      </DM.Trigger>
      <DM.Portal>
        <DM.Content align="end" sideOffset={6} className="z-50 w-80 rounded-lg border border-slate-200 bg-white shadow-lg">
          <div className="flex items-center justify-between border-b border-slate-100 px-3 py-2">
            <span className="text-sm font-semibold">Notifications</span>
            <button className="text-xs text-emerald-700 hover:underline" onClick={async () => { await post('/notifications/read', {}); qc.invalidateQueries({ queryKey: ['notifications'] }); qc.invalidateQueries({ queryKey: ['approval-counts'] }); }}>Mark all read</button>
          </div>
          <div className="max-h-96 overflow-y-auto">
            {(list.data ?? []).map((n) => (
              <DM.Item key={n.id} onSelect={() => n.link && nav(n.link)} className={cn('cursor-pointer border-b border-slate-50 px-3 py-2 text-sm outline-none hover:bg-slate-50', !n.read_at && 'bg-emerald-50/40')}>
                <div className="font-medium text-slate-800">{n.title}</div>
                {n.body && <div className="truncate text-xs text-slate-500">{n.body}</div>}
                <div className="text-[11px] text-slate-400">{ago(n.created_at)}</div>
              </DM.Item>
            ))}
            {list.data?.length === 0 && <div className="px-3 py-6 text-center text-sm text-slate-400">You're all caught up</div>}
          </div>
        </DM.Content>
      </DM.Portal>
    </DM.Root>
  );
}

function Profile() {
  const me = useSession((s) => s.me);
  const nav = useNavigate();
  return (
    <DM.Root>
      <DM.Trigger className="flex items-center gap-2 rounded-md px-2 py-1 hover:bg-slate-100">
        <span className="grid size-7 place-items-center rounded-full bg-emerald-700 text-xs font-semibold text-white">{me?.user.name?.[0]}</span>
        <span className="hidden text-sm font-medium text-slate-700 md:block">{me?.user.name}</span>
      </DM.Trigger>
      <DM.Portal>
        <DM.Content align="end" sideOffset={6} className="z-50 w-56 rounded-lg border border-slate-200 bg-white p-1 text-sm shadow-lg">
          <div className="px-2 py-1.5 text-xs text-slate-500">{me?.user.email}</div>
          <DM.Item onSelect={() => nav('/profile')} className="flex cursor-pointer items-center gap-2 rounded px-2 py-1.5 outline-none hover:bg-slate-100"><KeyRound className="size-4" />Password & security</DM.Item>
          <DM.Item onSelect={async () => { await post('/auth/logout').catch(() => null); useSession.getState().reset(); location.href = '/login'; }}
            className="flex cursor-pointer items-center gap-2 rounded px-2 py-1.5 text-red-600 outline-none hover:bg-red-50"><LogOut className="size-4" />Sign out</DM.Item>
        </DM.Content>
      </DM.Portal>
    </DM.Root>
  );
}

export default function AppShell() {
  const [mobile, setMobile] = useState(false);
  const me = useSession((s) => s.me);
  const support = useSession((s) => s.supportSessionId);
  const sub = me?.subscription;
  const daysLeft = sub ? Math.ceil((new Date(sub.ends_on).getTime() - Date.now()) / 86400000) : 999;
  return (
    <div className="flex h-full">
      <aside className="no-print hidden w-60 shrink-0 bg-emerald-900 lg:block"><Sidebar /></aside>
      {mobile && (
        <div className="fixed inset-0 z-40 lg:hidden">
          <div className="absolute inset-0 bg-slate-900/40" onClick={() => setMobile(false)} />
          <aside className="absolute inset-y-0 left-0 w-64 bg-emerald-900"><button className="absolute right-2 top-3 text-white" onClick={() => setMobile(false)} aria-label="Close menu"><X /></button><Sidebar onNavigate={() => setMobile(false)} /></aside>
        </div>
      )}
      <div className="flex min-w-0 flex-1 flex-col">
        {support && (
          <div className="no-print flex items-center justify-center gap-2 bg-red-600 px-3 py-1 text-xs font-medium text-white">
            <Eye className="size-3.5" />Support session (read-only) — all actions are audited
            <button className="underline" onClick={() => { useSession.getState().setSupport(null); location.href = '/platform'; }}>End</button>
          </div>
        )}
        {daysLeft <= 15 && <div className="no-print bg-amber-100 px-3 py-1 text-center text-xs text-amber-800">Subscription {daysLeft < 0 ? 'expired' : `ends in ${daysLeft} day(s)`} – contact support to renew.</div>}
        <header className="no-print flex h-14 shrink-0 items-center gap-3 border-b border-slate-200 bg-white px-3 lg:px-5">
          <button className="rounded p-1.5 text-slate-600 hover:bg-slate-100 lg:hidden" onClick={() => setMobile(true)} aria-label="Open menu"><Menu className="size-5" /></button>
          <div className="hidden text-sm font-semibold text-slate-800 sm:block">{me?.tenant?.name}</div>
          <LocationSwitcher />
          <div className="flex-1" />
          <RatesTicker />
          <ApprovalsBell />
          <Notifications />
          <Profile />
        </header>
        <main className="min-h-0 flex-1 overflow-y-auto">
          <Suspense fallback={<div className="space-y-3 p-6"><Skeleton className="h-8 w-48" /><Skeleton className="h-64 w-full" /></div>}>
            <Outlet />
          </Suspense>
        </main>
      </div>
    </div>
  );
}
