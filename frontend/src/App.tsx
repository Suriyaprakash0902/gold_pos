import { useQuery } from '@tanstack/react-query';
import { lazy, Suspense, useEffect, type ReactNode } from 'react';
import { Navigate, Route, Routes, useLocation } from 'react-router-dom';
import AppShell from './components/layout/AppShell';
import { Skeleton } from './components/ui';
import { ApiError, get } from './lib/api';
import { applyTheme } from './lib/theme';
import { appUrl } from './lib/base';
import { useCan, useCurrentLocation, useSession, type Me } from './store/session';

const L = (f: () => Promise<{ default: React.ComponentType }>) => lazy(f);
const Login = L(() => import('./pages/Login'));
const Dashboard = L(() => import('./pages/Dashboard'));
const Pos = L(() => import('./pages/Pos'));
const QuickSale = L(() => import('./pages/QuickSale'));
const Sales = L(() => import('./pages/Sales'));
const SaleDetail = L(() => import('./pages/SaleDetail'));
const InvoicePrint = L(() => import('./pages/InvoicePrint'));
const Approvals = L(() => import('./pages/Approvals'));
const Exchange = L(() => import('./pages/Exchange'));
const Chits = L(() => import('./pages/Chits'));
const Products = L(() => import('./pages/Products'));
const Inventory = L(() => import('./pages/Inventory'));
const Transfers = L(() => import('./pages/Transfers'));
const Purchases = L(() => import('./pages/Purchases'));
const PurchaseForm = L(() => import('./pages/PurchaseForm'));
const PurchaseDetail = L(() => import('./pages/PurchaseDetail'));
const Rates = L(() => import('./pages/Rates'));
const MastersPage = L(() => import('./pages/Masters'));
const Customers = L(() => import('./pages/Customers'));
const CustomerDetail = L(() => import('./pages/CustomerDetail'));
const Suppliers = L(() => import('./pages/Suppliers'));
const CashRegister = L(() => import('./pages/CashRegister'));
const Payments = L(() => import('./pages/Payments'));
const Expenses = L(() => import('./pages/Expenses'));
const Reports = L(() => import('./pages/Reports'));
const Users = L(() => import('./pages/Users'));
const Roles = L(() => import('./pages/Roles'));
const Locations = L(() => import('./pages/Locations'));
const AuditLogs = L(() => import('./pages/AuditLogs'));
const SettingsPage = L(() => import('./pages/Settings'));
const Profile = L(() => import('./pages/Profile'));
const Platform = L(() => import('./pages/Platform'));

const Loading = () => <div className="space-y-3 p-8"><Skeleton className="h-8 w-64" /><Skeleton className="h-72 w-full" /></div>;

function Guard({ perms, children }: { perms?: string[]; children: ReactNode }) {
  const can = useCan();
  if (perms && !can(...perms)) return <div className="p-10 text-center text-sm text-slate-500">You do not have access to this page. Ask your administrator.</div>;
  return <>{children}</>;
}

function Authed() {
  const setMe = useSession((s) => s.setMe);
  const loc = useLocation();
  const me = useQuery({
    queryKey: ['me'],
    queryFn: async () => { const r = await get<{ data: Me }>('/me'); setMe(r.data); return r.data; },
    retry: false,
    staleTime: 60_000,
  });
  // Theme follows the current location (set by the platform super admin).
  const current = useCurrentLocation();
  const themeColor = current?.theme_color;
  useEffect(() => { if (me.data?.tenant) applyTheme(themeColor); }, [themeColor, me.data?.tenant]);
  if (me.isLoading) return <Loading />;
  if (me.error) {
    const e = me.error as ApiError;
    if (e.code === 'support_session_required') return <Navigate to="/platform" replace />;
    if (e.status === 401 || e.status === 419) return <Navigate to={`/login?next=${encodeURIComponent(loc.pathname)}`} replace />;
    return <div className="p-10 text-center"><div className="text-lg font-semibold text-red-700">{e.message}</div><a className="mt-2 inline-block text-sm text-emerald-700 underline" href={appUrl('/login')}>Back to sign in</a></div>;
  }
  if (me.data?.user.is_super_admin && !me.data.tenant) return <Navigate to="/platform" replace />;

  return (
    <Routes>
      <Route path="sales/:id/print" element={<InvoicePrint />} />
      <Route element={<AppShell />}>
        <Route index element={<Guard perms={['dashboard.view']}><Dashboard /></Guard>} />
        <Route path="pos" element={<Guard perms={['sales.create']}><Pos /></Guard>} />
        <Route path="quick-sale" element={<Guard perms={['sales.quick_sale']}><QuickSale /></Guard>} />
        <Route path="sales" element={<Guard perms={['sales.view']}><Sales /></Guard>} />
        <Route path="sales/:id" element={<Guard perms={['sales.view', 'sales.create']}><SaleDetail /></Guard>} />
        <Route path="approvals" element={<Approvals />} />
        <Route path="exchange" element={<Guard perms={['exchange.view', 'exchange.create']}><Exchange /></Guard>} />
        <Route path="chits" element={<Guard perms={['chit.view']}><Chits /></Guard>} />
        <Route path="products" element={<Guard perms={['products.view']}><Products /></Guard>} />
        <Route path="inventory" element={<Guard perms={['inventory.view']}><Inventory /></Guard>} />
        <Route path="transfers" element={<Guard perms={['inventory.transfer', 'inventory.view']}><Transfers /></Guard>} />
        <Route path="purchases" element={<Guard perms={['purchases.view']}><Purchases /></Guard>} />
        <Route path="purchases/new" element={<Guard perms={['purchases.create']}><PurchaseForm /></Guard>} />
        <Route path="purchases/:id" element={<Guard perms={['purchases.view']}><PurchaseDetail /></Guard>} />
        <Route path="rates" element={<Guard perms={['metal_rates.view']}><Rates /></Guard>} />
        <Route path="masters" element={<Guard perms={['categories.manage', 'purities.manage']}><MastersPage /></Guard>} />
        <Route path="customers" element={<Guard perms={['customers.view', 'customers.manage']}><Customers /></Guard>} />
        <Route path="customers/:id" element={<Guard perms={['customers.view', 'customers.manage']}><CustomerDetail /></Guard>} />
        <Route path="suppliers" element={<Guard perms={['suppliers.view', 'suppliers.manage']}><Suppliers /></Guard>} />
        <Route path="cash-register" element={<Guard perms={['cash_register.use', 'cash_register.view_all']}><CashRegister /></Guard>} />
        <Route path="payments" element={<Guard perms={['payments.view']}><Payments /></Guard>} />
        <Route path="expenses" element={<Guard perms={['expenses.view', 'expenses.manage']}><Expenses /></Guard>} />
        <Route path="reports" element={<Reports />} />
        <Route path="users" element={<Guard perms={['users.manage']}><Users /></Guard>} />
        <Route path="roles" element={<Guard perms={['roles.manage']}><Roles /></Guard>} />
        <Route path="locations" element={<Guard perms={['locations.manage']}><Locations /></Guard>} />
        <Route path="audit-logs" element={<Guard perms={['audit_logs.view']}><AuditLogs /></Guard>} />
        <Route path="settings" element={<Guard perms={['settings.manage']}><SettingsPage /></Guard>} />
        <Route path="profile" element={<Profile />} />
        <Route path="*" element={<div className="p-10 text-center text-slate-500">Page not found</div>} />
      </Route>
    </Routes>
  );
}

export default function App() {
  return (
    <Suspense fallback={<Loading />}>
      <Routes>
        <Route path="/login" element={<Login />} />
        <Route path="/platform/*" element={<Platform />} />
        <Route path="/*" element={<Authed />} />
      </Routes>
    </Suspense>
  );
}
