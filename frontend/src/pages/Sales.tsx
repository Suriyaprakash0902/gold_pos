import { useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { DataTable, type Col } from '@/components/DataTable';
import { useDebounced } from '@/components/SearchSelect';
import { Badge, Input, PageHeader, Select, StatusBadge } from '@/components/ui';
import { dateTime, grams, money, monthStart, today } from '@/lib/format';

type Row = { id: number; invoice_number: string | null; quotation_number: string | null; sale_type: string; status: string; customer: { name: string; mobile: string } | null; cashier: string; location: string;
  total_net_weight: string; invoice_total: string; paid_amount: string; balance_due: string; exchange_credit: string; finalized_at: string | null; created_at: string };

export default function Sales() {
  const nav = useNavigate();
  const [q, setQ] = useState('');
  const [status, setStatus] = useState('');
  const [type, setType] = useState('');
  const [from, setFrom] = useState(monthStart());
  const [to, setTo] = useState(today());
  const [due, setDue] = useState(false);
  const dq = useDebounced(q);
  const cols: Col<Row>[] = [
    { header: 'Invoice', cell: ({ row: { original: r } }) => <div><div className="font-medium">{r.invoice_number ?? r.quotation_number ?? `#${r.id}`}</div>{r.sale_type === 'quick' && <Badge tone="gold">Quick</Badge>}</div> },
    { header: 'Date', sortKey: 'finalized_at', cell: ({ row: { original: r } }) => <span className="text-xs text-slate-600">{dateTime(r.finalized_at ?? r.created_at)}</span> },
    { header: 'Customer', cell: ({ row: { original: r } }) => <div>{r.customer?.name ?? 'Walk-in'}<div className="text-xs text-slate-500">{r.customer?.mobile}</div></div> },
    { header: 'Net wt', align: 'right', cell: ({ row: { original: r } }) => grams(r.total_net_weight) },
    { header: 'Total', align: 'right', sortKey: 'invoice_total', cell: ({ row: { original: r } }) => <b>{money(r.invoice_total)}</b> },
    { header: 'Old gold', align: 'right', cell: ({ row: { original: r } }) => Number(r.exchange_credit) ? money(r.exchange_credit) : '—' },
    { header: 'Due', align: 'right', cell: ({ row: { original: r } }) => Number(r.balance_due) ? <span className="font-medium text-amber-700">{money(r.balance_due)}</span> : '—' },
    { header: 'Status', cell: ({ row: { original: r } }) => <StatusBadge status={r.status} /> },
    { header: 'Cashier', cell: ({ row: { original: r } }) => <span className="text-xs">{r.cashier}</span> },
  ];
  return (
    <div className="p-4 lg:p-6">
      <PageHeader title="Sales" subtitle="Invoices, held bills and quotations" />
      <DataTable<Row> endpoint="/sales" columns={cols} onRowClick={(r) => nav(r.status === 'held' || r.status === 'quotation' ? `/pos?resume=${r.id}` : `/sales/${r.id}`)}
        params={{ q: dq, status, sale_type: type, from, to, due: due ? 1 : undefined }}
        toolbar={<>
          <Input className="w-64" placeholder="Invoice no / customer / mobile" value={q} onChange={(e) => setQ(e.target.value)} />
          <Select className="w-40" value={status} onChange={(e) => setStatus(e.target.value)} placeholder="All invoices">
            {['finalized', 'partially_returned', 'returned', 'cancelled', 'held', 'quotation'].map((s) => <option key={s} value={s}>{s.replace('_', ' ')}</option>)}
          </Select>
          <Select className="w-32" value={type} onChange={(e) => setType(e.target.value)} placeholder="All types"><option value="standard">POS</option><option value="quick">Quick sale</option></Select>
          <Input type="date" className="w-36" value={from} onChange={(e) => setFrom(e.target.value)} aria-label="From" />
          <Input type="date" className="w-36" value={to} onChange={(e) => setTo(e.target.value)} aria-label="To" />
          <label className="flex items-center gap-1.5 text-sm"><input type="checkbox" checked={due} onChange={(e) => setDue(e.target.checked)} />Dues only</label>
        </>} />
    </div>
  );
}
