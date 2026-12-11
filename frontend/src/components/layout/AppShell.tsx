import * as DM from '@radix-ui/react-dropdown-menu';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import {
  BarChart3, Bell, Boxes, Building2, ClipboardCheck, Coins, FileText, Gem, Landmark, LayoutDashboard, LogOut, Menu,
  Receipt, RefreshCcw, ScrollText, Settings, ShieldCheck, ShoppingBag, ShoppingCart, Tags, Truck, UserCog, Users, Wallet, X, Zap, Scale, KeyRound, Eye, PiggyBank,
  AlertTriangle, Check, ChevronDown, MapPin,
} from 'lucide-react';
import { Suspense, useState, type ReactNode } from 'react';
import { NavLink, Outlet, useNavigate } from 'react-router-dom';
import { toast } from 'sonner';
import { get, post } from '@/lib/api';
import { appUrl } from '@/lib/base';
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
    { to: '/chits', label: 'Chit Schemes', icon: <PiggyBank />, perms: ['chit.view'] },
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

const initials = (name?: string) => (name ?? '?').replace(/\(.*?\)/g, '').trim().split(/\s+/).slice(0, 2).map((w) => w[0]?.toUpperCase()).join('') || '?';
const iconBtn = 'relative grid size-9 shrink-0 place-items-center rounded-full text-slate-500 transition hover:bg-slate-100 hover:text-slate-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-emerald-600/30';

function Sidebar({ onNavigate }: { onNavigate?: () => void }) {
  const can = useCan();
  const counts = useApprovalCounts();
  const me = useSession((s) => s.me);
  const current = useCurrentLocation();
  return (
    <nav className="flex h-full flex-col bg-linear-to-b from-emerald-900 to-emerald-950">
      <div className="flex items-center gap-3 px-5 pb-5 pt-5">
        <div className="grid size-10 shrink-0 place-items-center rounded-xl bg-linear-to-br from-gold-400 to-gold-600 text-white shadow-lg shadow-black/20"><Scale className="size-5" /></div>
        <div className="min-w-0 leading-tight">
          <div className="text-[15px] font-bold tracking-tight text-white">Swarna POS</div>
          <div className="truncate text-xs text-white/55" title={me?.tenant?.name}>{me?.tenant?.name}</div>
        </div>
      </div>
      <div className="scroll-thin flex-1 space-y-5 overflow-y-auto px-3 pb-4">
        {groups.map((g) => {
          const items = g.items.filter((i) => !i.perms || can(...i.perms));
          if (!items.length) return null;
          return (
            <div key={g.title || 'main'} className="space-y-0.5">
              {g.title && <div className="px-3 pb-1.5 text-[10.5px] font-semibold uppercase tracking-[0.12em] text-white/40">{g.title}</div>}
              {items.map((i) => {
                const badge = i.badge === 'approvals' ? (counts.data?.inbox ?? 0) + (counts.data?.ready_to_use ?? 0) : 0;
                return (
                  <NavLink key={i.to} to={i.to} end={i.to === '/'} onClick={onNavigate}
                    className={({ isActive }) => cn('group relative flex items-center gap-3 rounded-lg px-3 py-2 text-[13.5px] font-medium transition-colors [&_svg]:size-[18px] [&_svg]:shrink-0',
                      isActive
                        ? 'bg-white/12 text-white shadow-sm ring-1 ring-white/10 [&_svg]:text-gold-400 before:absolute before:inset-y-2 before:-left-3 before:w-1 before:rounded-r-full before:bg-gold-400'
                        : 'text-white/70 hover:bg-white/6 hover:text-white [&_svg]:text-white/50 hover:[&_svg]:text-white/90')}>
                    {i.icon}<span className="flex-1 truncate">{i.label}</span>
                    {badge > 0 && <span className="grid min-w-5 place-items-center rounded-full bg-gold-500 px-1.5 text-[10px] font-bold leading-5 text-white">{badge}</span>}
                  </NavLink>
                );
              })}
            </div>
          );
        })}
      </div>
      {current && (
        <div className="m-3 flex items-center gap-2.5 rounded-xl bg-white/6 px-3 py-2.5 ring-1 ring-white/10">
          <MapPin className="size-4 shrink-0 text-gold-400" />
          <div className="min-w-0 leading-tight">
            <div className="truncate text-xs font-semibold text-white">{current.name}</div>
            <div className="truncate text-[11px] text-white/50">{current.city || current.code}</div>
          </div>
        </div>
      )}
    </nav>
  );
}

function RatesTicker() {
  const rates = useRates();
  const show = (rates.data ?? []).filter((r) => r.sell && (r.is_reference || ['22K', '18K', '925'].includes(r.label))).slice(0, 4);
  if (rates.isLoading) return <Skeleton className="hidden h-8 w-72 rounded-full lg:block" />;
  const stale = (rates.data ?? []).some((r) => r.is_reference && r.sell && !r.sell.is_current);
  return (
    <NavLink to="/rates" title="Today's selling rates (per gram)" className="hidden min-w-0 items-center gap-2 lg:flex">
      {stale && (
        <span className="flex shrink-0 items-center gap-1.5 whitespace-nowrap rounded-full bg-red-50 px-3 py-1.5 text-xs font-semibold text-red-700 ring-1 ring-red-200 transition hover:bg-red-100">
          <AlertTriangle className="size-3.5" />Rates not updated
        </span>
      )}
      <span className="hidden items-center divide-x divide-slate-200 rounded-full border border-slate-200 bg-slate-50/80 py-1 text-xs transition hover:border-slate-300 hover:bg-white xl:flex">
        {show.map((r) => (
          <span key={r.purity_id} className="num flex items-center gap-1.5 whitespace-nowrap px-3">
            <span className={cn('size-1.5 rounded-full', r.metal_code === 'gold' ? 'bg-gold-500' : 'bg-slate-400')} />
            <span className={cn('font-semibold', r.metal_code === 'gold' ? 'text-gold-700' : 'text-slate-600')}>{r.label}</span>
            <span className="font-medium text-slate-700">{money(r.sell?.rate_per_gram)}</span>
          </span>
        ))}
      </span>
    </NavLink>
  );
}

function LocationSwitcher() {
  const me = useSession((s) => s.me);
  const setLocation = useSession((s) => s.setLocation);
  const current = useCurrentLocation();
  const qc = useQueryClient();
  const locs = me?.locations ?? [];
  const pill = 'flex min-w-0 max-w-64 items-center gap-2 rounded-full border border-slate-200 bg-white py-1.5 pl-2 pr-3 text-sm font-medium text-slate-700 shadow-xs';
  const dot = <span className="grid size-6 shrink-0 place-items-center rounded-full bg-emerald-50 text-emerald-700"><MapPin className="size-3.5" /></span>;
  if (locs.length <= 1) return <span className={pill}>{dot}<span className="truncate">{current?.name}</span></span>;
  const pick = async (id: number) => {
    if (id === current?.id) return;
    setLocation(id);
    try { await post('/locations/switch', { location_id: id }); } catch { /* server re-validates every request */ }
    qc.invalidateQueries();
    toast.success(`Switched to ${locs.find((l) => l.id === id)?.name}`);
  };
  return (
    <DM.Root>
      <DM.Trigger aria-label="Switch location" className={cn(pill, 'transition hover:border-slate-300 hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-emerald-600/30 data-[state=open]:border-emerald-300 data-[state=open]:ring-2 data-[state=open]:ring-emerald-600/15')}>
        {dot}<span className="truncate">{current?.name}</span><ChevronDown className="size-4 shrink-0 text-slate-400" />
      </DM.Trigger>
      <DM.Portal>
        <DM.Content align="start" sideOffset={8} className="z-50 w-64 rounded-xl border border-slate-200 bg-white p-1.5 shadow-xl shadow-slate-900/10">
          <div className="px-2.5 pb-1.5 pt-1 text-[11px] font-semibold uppercase tracking-wider text-slate-400">Switch location</div>
          {locs.map((l) => (
            <DM.Item key={l.id} onSelect={() => pick(l.id)}
              className={cn('flex cursor-pointer items-center gap-2.5 rounded-lg px-2.5 py-2 text-sm outline-none data-highlighted:bg-slate-100', l.id === current?.id && 'bg-emerald-50 data-highlighted:bg-emerald-50')}>
              <span className="size-2.5 shrink-0 rounded-full ring-2 ring-white" style={{ background: l.theme_color || 'var(--brand)' }} />
              <span className="min-w-0 flex-1 leading-tight">
                <span className="block truncate font-medium text-slate-800">{l.name}</span>
                <span className="block truncate text-xs text-slate-500">{[l.code, l.city].filter(Boolean).join(' · ')}</span>
              </span>
              {l.id === current?.id && <Check className="size-4 shrink-0 text-emerald-600" />}
            </DM.Item>
          ))}
        </DM.Content>
      </DM.Portal>
    </DM.Root>
  );
}

function ApprovalsBell() {
  const c = useApprovalCounts();
  const inbox = c.data?.inbox ?? 0;
  const ready = c.data?.ready_to_use ?? 0;
  return (
    <NavLink to="/approvals" title={`${inbox} waiting for you · ${ready} approved for you`} aria-label="Approvals"
      className={cn(iconBtn, inbox > 0 && 'bg-amber-50 text-amber-700 hover:bg-amber-100 hover:text-amber-800')}>
      <ClipboardCheck className="size-[19px]" />
      {inbox > 0 && <span className="absolute -right-0.5 -top-0.5 grid min-w-[18px] place-items-center rounded-full bg-amber-500 px-1 text-[10px] font-bold leading-[18px] text-white ring-2 ring-white">{inbox}</span>}
      {!inbox && ready > 0 && <span className="absolute right-1 top-1 size-2.5 rounded-full bg-emerald-500 ring-2 ring-white" />}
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
      <DM.Trigger className={cn(iconBtn, 'data-[state=open]:bg-slate-100 data-[state=open]:text-slate-800')} aria-label="Notifications">
        <Bell className="size-[19px]" />
        {unread > 0 && <span className="absolute -right-0.5 -top-0.5 grid min-w-[18px] place-items-center rounded-full bg-red-500 px-1 text-[10px] font-bold leading-[18px] text-white ring-2 ring-white">{unread > 99 ? '99+' : unread}</span>}
      </DM.Trigger>
      <DM.Portal>
        <DM.Content align="end" sideOffset={8} className="z-50 w-[22rem] overflow-hidden rounded-xl border border-slate-200 bg-white shadow-xl shadow-slate-900/10">
          <div className="flex items-center justify-between border-b border-slate-100 px-4 py-3">
            <span className="text-sm font-semibold text-slate-800">Notifications</span>
            <button className="text-xs font-medium text-emerald-700 hover:text-emerald-800" onClick={async () => { await post('/notifications/read', {}); qc.invalidateQueries({ queryKey: ['notifications'] }); qc.invalidateQueries({ queryKey: ['approval-counts'] }); }}>Mark all read</button>
          </div>
          <div className="scroll-thin max-h-96 overflow-y-auto p-1.5">
            {(list.data ?? []).map((n) => (
              <DM.Item key={n.id} onSelect={() => n.link && nav(n.link)} className="flex cursor-pointer gap-3 rounded-lg px-2.5 py-2.5 text-sm outline-none data-highlighted:bg-slate-50">
                <span className={cn('mt-1.5 size-2 shrink-0 rounded-full', n.read_at ? 'bg-transparent' : 'bg-emerald-500')} />
                <span className="min-w-0 flex-1">
                  <span className={cn('block text-slate-800', !n.read_at && 'font-semibold')}>{n.title}</span>
                  {n.body && <span className="block truncate text-xs text-slate-500">{n.body}</span>}
                  <span className="mt-0.5 block text-[11px] text-slate-400">{ago(n.created_at)}</span>
                </span>
              </DM.Item>
            ))}
            {list.isLoading && <div className="space-y-2 p-2"><Skeleton className="h-10 w-full" /><Skeleton className="h-10 w-full" /></div>}
            {list.data?.length === 0 && <div className="flex flex-col items-center gap-2 px-3 py-8 text-sm text-slate-400"><Bell className="size-6 text-slate-300" />You're all caught up</div>}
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
      <DM.Trigger className="flex min-w-0 items-center gap-2.5 rounded-full py-1 pl-1 pr-2 transition hover:bg-slate-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-emerald-600/30 data-[state=open]:bg-slate-100">
        <span className="grid size-8 shrink-0 place-items-center rounded-full bg-linear-to-br from-emerald-600 to-emerald-800 text-xs font-semibold text-white shadow-sm">{initials(me?.user.name)}</span>
        <span className="hidden min-w-0 max-w-40 text-left leading-tight md:block">
          <span className="block truncate text-sm font-semibold text-slate-800" title={me?.user.name}>{me?.user.name}</span>
          <span className="block truncate text-[11px] text-slate-500">{me?.user.email}</span>
        </span>
        <ChevronDown className="hidden size-4 shrink-0 text-slate-400 md:block" />
      </DM.Trigger>
      <DM.Portal>
        <DM.Content align="end" sideOffset={8} className="z-50 w-64 rounded-xl border border-slate-200 bg-white p-1.5 text-sm shadow-xl shadow-slate-900/10">
          <div className="flex items-center gap-3 rounded-lg bg-slate-50 px-3 py-2.5">
            <span className="grid size-9 shrink-0 place-items-center rounded-full bg-linear-to-br from-emerald-600 to-emerald-800 text-xs font-semibold text-white">{initials(me?.user.name)}</span>
            <span className="min-w-0 leading-tight">
              <span className="block truncate font-semibold text-slate-800">{me?.user.name}</span>
              <span className="block truncate text-xs text-slate-500">{me?.user.email}</span>
            </span>
          </div>
          <div className="my-1.5 h-px bg-slate-100" />
          <DM.Item onSelect={() => nav('/profile')} className="flex cursor-pointer items-center gap-2.5 rounded-lg px-2.5 py-2 text-slate-700 outline-none data-highlighted:bg-slate-100"><KeyRound className="size-4 text-slate-400" />Password & security</DM.Item>
          <DM.Item onSelect={async () => { await post('/auth/logout').catch(() => null); useSession.getState().reset(); location.href = appUrl('/login'); }}
            className="flex cursor-pointer items-center gap-2.5 rounded-lg px-2.5 py-2 text-red-600 outline-none data-highlighted:bg-red-50"><LogOut className="size-4" />Sign out</DM.Item>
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
      <aside className="no-print hidden w-64 shrink-0 lg:block"><Sidebar /></aside>
      {mobile && (
        <div className="fixed inset-0 z-40 lg:hidden">
          <div className="absolute inset-0 bg-slate-900/50 backdrop-blur-sm" onClick={() => setMobile(false)} />
          <aside className="absolute inset-y-0 left-0 w-72 shadow-2xl"><button className="absolute right-3 top-5 z-10 grid size-8 place-items-center rounded-full text-white/70 hover:bg-white/10 hover:text-white" onClick={() => setMobile(false)} aria-label="Close menu"><X className="size-5" /></button><Sidebar onNavigate={() => setMobile(false)} /></aside>
        </div>
      )}
      <div className="flex min-w-0 flex-1 flex-col">
        {support && (
          <div className="no-print flex items-center justify-center gap-2 bg-red-600 px-3 py-1 text-xs font-medium text-white">
            <Eye className="size-3.5" />Support session (read-only) — all actions are audited
            <button className="underline" onClick={() => { useSession.getState().setSupport(null); location.href = appUrl('/platform'); }}>End</button>
          </div>
        )}
        {daysLeft <= 15 && <div className="no-print bg-amber-100 px-3 py-1 text-center text-xs text-amber-800">Subscription {daysLeft < 0 ? 'expired' : `ends in ${daysLeft} day(s)`} – contact support to renew.</div>}
        <header className="no-print relative z-20 flex h-16 shrink-0 items-center gap-3 border-b border-slate-200/80 bg-white/90 px-3 backdrop-blur lg:px-6">
          <button className={cn(iconBtn, 'lg:hidden')} onClick={() => setMobile(true)} aria-label="Open menu"><Menu className="size-5" /></button>
          <LocationSwitcher />
          <div className="min-w-0 flex-1" />
          <RatesTicker />
          <div className="mx-1 hidden h-7 w-px bg-slate-200 lg:block" />
          <div className="flex shrink-0 items-center gap-1">
            <ApprovalsBell />
            <Notifications />
          </div>
          <div className="mx-1 h-7 w-px bg-slate-200" />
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
