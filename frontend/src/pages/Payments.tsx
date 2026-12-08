import { useState } from 'react';
import { DataTable, type Col } from '@/components/DataTable';
import { useDebounced } from '@/components/SearchSelect';
import { Badge, Input, PageHeader, Select, StatusBadge } from '@/components/ui';
import { dateTime, label, money, monthStart, today } from '@/lib/format';

type P = { id: number; payment_number: string; direction: string; purpose: string; method: string; amount: string; reference_no: string | null; status: string; customer: { name: string } | null; supplier: { name: string } | null; creator: { name: string }; paid_at: string };

export default function Payments() {
  const [q, setQ] = useState('');
  const dq = useDebounced(q);
  const [method, setMethod] = useState('');
  const [direction, setDirection] = useState('');
  const [from, setFrom] = useState(monthStart());
  const [to, setTo] = useState(today());
  const cols: Col<P>[] = [
    { header: 'Receipt', cell: ({ row: { original: r } }) => <b>{r.payment_number}</b> },
    { header: 'When', sortKey: 'paid_at', cell: ({ row: { original: r } }) => <span className="text-xs">{dateTime(r.paid_at)}</span> },
    { header: 'For', cell: ({ row: { original: r } }) => <div>{label(r.purpose)}<div className="text-xs text-slate-500">{r.customer?.name ?? r.supplier?.name}</div></div> },
    { header: 'Method', cell: ({ row: { original: r } }) => <div>{label(r.method)}<div className="text-xs text-slate-500">{r.reference_no}</div></div> },
    { header: 'Amount', align: 'right', sortKey: 'amount', cell: ({ row: { original: r } }) => <span className={r.direction === 'in' ? 'text-emerald-700' : 'text-red-600'}>{r.direction === 'in' ? '+' : '−'}{money(r.amount)}</span> },
    { header: 'Status', cell: ({ row: { original: r } }) => r.status === 'completed' ? <Badge tone="emerald">ok</Badge> : <StatusBadge status={r.status} /> },
    { header: 'By', cell: ({ row: { original: r } }) => <span className="text-xs">{r.creator?.name}</span> },
  ];
  return (
    <div className="p-4 lg:p-6">
      <PageHeader title="Payments" subtitle="Every receipt and payout. Finalised payments are never deleted – corrections appear as reversals." />
      <DataTable<P> endpoint="/payments" columns={cols} params={{ q: dq, method, direction, from, to }} toolbar={<>
        <Input className="w-52" placeholder="Receipt / reference" value={q} onChange={(e) => setQ(e.target.value)} />
        <Select className="w-32" value={method} onChange={(e) => setMethod(e.target.value)} placeholder="All methods">{['cash', 'card', 'upi', 'bank', 'cheque'].map((m) => <option key={m} value={m}>{label(m)}</option>)}</Select>
        <Select className="w-28" value={direction} onChange={(e) => setDirection(e.target.value)} placeholder="In & out"><option value="in">In</option><option value="out">Out</option></Select>
        <Input type="date" className="w-36" value={from} onChange={(e) => setFrom(e.target.value)} /><Input type="date" className="w-36" value={to} onChange={(e) => setTo(e.target.value)} />
      </>} />
    </div>
  );
}
