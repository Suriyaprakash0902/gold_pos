import { Plus } from 'lucide-react';
import { useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { DataTable, type Col } from '@/components/DataTable';
import { useDebounced } from '@/components/SearchSelect';
import { Button, Input, PageHeader, Select, StatusBadge } from '@/components/ui';
import { date, money, monthStart, today } from '@/lib/format';
import { useCan } from '@/store/session';

type P = { id: number; purchase_number: string | null; supplier_invoice_no: string | null; status: string; supplier: { name: string }; purchase_date: string; total_amount: string; paid_amount: string; balance_amount: string; creator: { name: string } };

export default function Purchases() {
  const can = useCan();
  const nav = useNavigate();
  const [q, setQ] = useState('');
  const dq = useDebounced(q);
  const [status, setStatus] = useState('');
  const [from, setFrom] = useState(monthStart());
  const [to, setTo] = useState(today());
  const cols: Col<P>[] = [
    { header: 'Purchase', cell: ({ row: { original: r } }) => <div className="font-medium">{r.purchase_number ?? `Draft #${r.id}`}<div className="text-xs text-slate-500">{r.supplier_invoice_no}</div></div> },
    { header: 'Date', sortKey: 'purchase_date', cell: ({ row: { original: r } }) => date(r.purchase_date) },
    { header: 'Supplier', cell: ({ row: { original: r } }) => r.supplier?.name },
    { header: 'Total', align: 'right', sortKey: 'total_amount', cell: ({ row: { original: r } }) => <b>{money(r.total_amount)}</b> },
    { header: 'Paid', align: 'right', cell: ({ row: { original: r } }) => money(r.paid_amount) },
    { header: 'Balance', align: 'right', cell: ({ row: { original: r } }) => Number(r.balance_amount) && r.status === 'finalized' ? <span className="font-medium text-amber-700">{money(r.balance_amount)}</span> : '—' },
    { header: 'Status', cell: ({ row: { original: r } }) => <StatusBadge status={r.status} /> },
    { header: 'By', cell: ({ row: { original: r } }) => <span className="text-xs">{r.creator?.name}</span> },
  ];
  return (
    <div className="p-4 lg:p-6">
      <PageHeader title="Purchases" subtitle="Purchase orders, goods receipt and supplier invoices"
        actions={can('purchases.create') && <Button onClick={() => nav('/purchases/new')} icon={<Plus className="size-4" />}>New purchase</Button>} />
      <DataTable<P> endpoint="/purchases" columns={cols} params={{ q: dq, status, from, to }} onRowClick={(r) => nav(`/purchases/${r.id}`)} toolbar={<>
        <Input className="w-56" placeholder="Number / supplier invoice" value={q} onChange={(e) => setQ(e.target.value)} />
        <Select className="w-44" value={status} onChange={(e) => setStatus(e.target.value)} placeholder="All">{['draft', 'ordered', 'pending_approval', 'finalized', 'cancelled'].map((s) => <option key={s} value={s}>{s.replace('_', ' ')}</option>)}</Select>
        <Input type="date" className="w-36" value={from} onChange={(e) => setFrom(e.target.value)} /><Input type="date" className="w-36" value={to} onChange={(e) => setTo(e.target.value)} />
      </>} />
    </div>
  );
}
