import { Plus } from 'lucide-react';
import { useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { QuickCustomerDialog } from '@/components/billing';
import { DataTable, type Col } from '@/components/DataTable';
import { useDebounced } from '@/components/SearchSelect';
import { Button, Input, PageHeader, Toggle } from '@/components/ui';
import { money } from '@/lib/format';
import { useCan } from '@/store/session';

type C = { id: number; name: string; mobile: string | null; city: string | null; gstin: string | null; balance: string; advance_balance: string; credit_limit: string; loyalty_points: number };

export default function Customers() {
  const can = useCan();
  const nav = useNavigate();
  const [q, setQ] = useState('');
  const dq = useDebounced(q);
  const [due, setDue] = useState(false);
  const [adv, setAdv] = useState(false);
  const [create, setCreate] = useState<string | null>(null);
  const cols: Col<C>[] = [
    { header: 'Customer', sortKey: 'name', cell: ({ row: { original: r } }) => <div className="font-medium">{r.name}<div className="text-xs text-slate-500">{r.city}</div></div> },
    { header: 'Mobile', cell: ({ row: { original: r } }) => <span className="num">{r.mobile}</span> },
    { header: 'GSTIN', cell: ({ row: { original: r } }) => <span className="text-xs">{r.gstin}</span> },
    { header: 'Outstanding', align: 'right', sortKey: 'balance', cell: ({ row: { original: r } }) => Number(r.balance) > 0 ? <span className="font-medium text-amber-700">{money(r.balance)}</span> : '—' },
    { header: 'Advance / credit', align: 'right', cell: ({ row: { original: r } }) => Number(r.advance_balance) > 0 ? <span className="text-emerald-700">{money(r.advance_balance)}</span> : '—' },
    { header: 'Credit limit', align: 'right', cell: ({ row: { original: r } }) => money(r.credit_limit) },
    { header: 'Points', align: 'right', cell: ({ row: { original: r } }) => r.loyalty_points || '—' },
  ];
  return (
    <div className="p-4 lg:p-6">
      <PageHeader title="Customers" actions={can('customers.manage') && <Button onClick={() => setCreate('')} icon={<Plus className="size-4" />}>New customer</Button>} />
      <DataTable<C> endpoint="/customers" columns={cols} defaultSort="name" params={{ q: dq, outstanding: due ? 1 : undefined, advance: adv ? 1 : undefined }} onRowClick={(r) => nav(`/customers/${r.id}`)}
        toolbar={<><Input className="w-64" placeholder="Name / mobile / GSTIN" value={q} onChange={(e) => setQ(e.target.value)} autoFocus /><Toggle checked={due} onChange={setDue} label="With dues" /><Toggle checked={adv} onChange={setAdv} label="With advance" /></>} />
      <QuickCustomerDialog initial={create} onClose={() => setCreate(null)} onCreated={(c) => { setCreate(null); nav(`/customers/${c.id}`); }} />
    </div>
  );
}
