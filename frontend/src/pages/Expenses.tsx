import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Plus, Undo2 } from 'lucide-react';
import { useMemo, useState } from 'react';
import { toast } from 'sonner';
import { DataTable, type Col } from '@/components/DataTable';
import { Button, Dialog, Field, Input, NumInput, PageHeader, Select, StatusBadge, Textarea } from '@/components/ui';
import { errMsg, get, newIdemKey, post } from '@/lib/api';
import { date, label, money, monthStart, today } from '@/lib/format';
import { useCan } from '@/store/session';

type E = { id: number; expense_number: string; expense_date: string; category: { name: string }; amount: string; tax_amount: string; payment_method: string; description: string | null; status: string; creator: { name: string } };

export default function Expenses() {
  const can = useCan();
  const qc = useQueryClient();
  const [from, setFrom] = useState(monthStart());
  const [to, setTo] = useState(today());
  const [cat, setCat] = useState<number | ''>('');
  const [open, setOpen] = useState(false);
  const [rev, setRev] = useState<E | null>(null);
  const cats = useQuery({ queryKey: ['exp-cats'], queryFn: () => get<{ data: { id: number; name: string }[] }>('/expense-categories').then((r) => r.data) });
  const cols: Col<E>[] = [
    { header: 'No.', cell: ({ row: { original: r } }) => <b>{r.expense_number}</b> }, { header: 'Date', sortKey: 'expense_date', cell: ({ row: { original: r } }) => date(r.expense_date) },
    { header: 'Category', cell: ({ row: { original: r } }) => r.category?.name }, { header: 'Description', cell: ({ row: { original: r } }) => <span className="text-sm">{r.description}</span> },
    { header: 'Paid by', cell: ({ row: { original: r } }) => label(r.payment_method) },
    { header: 'Amount', align: 'right', sortKey: 'amount', cell: ({ row: { original: r } }) => money(Number(r.amount) + Number(r.tax_amount)) },
    { header: 'Status', cell: ({ row: { original: r } }) => <StatusBadge status={r.status} /> },
    { header: '', id: 'a', cell: ({ row: { original: r } }) => can('expenses.manage') && r.status === 'posted' ? <Button size="xs" variant="ghost" onClick={() => setRev(r)} icon={<Undo2 className="size-3.5" />}>Reverse</Button> : null },
  ];
  const [reason, setReason] = useState('');
  const reverse = useMutation({ mutationFn: () => post(`/expenses/${rev!.id}/reverse`, { reason }), onSuccess: () => { toast.success('Reversed'); qc.invalidateQueries({ queryKey: ['table'] }); setRev(null); setReason(''); }, onError: (e) => toast.error(errMsg(e)) });
  return (
    <div className="p-4 lg:p-6">
      <PageHeader title="Expenses" actions={can('expenses.manage') && <Button onClick={() => setOpen(true)} icon={<Plus className="size-4" />}>Record expense</Button>} />
      <DataTable<E> endpoint="/expenses" columns={cols} params={{ from, to, expense_category_id: cat }} toolbar={<>
        <Select className="w-44" value={cat} onChange={(e) => setCat(Number(e.target.value) || '')} placeholder="All categories">{cats.data?.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}</Select>
        <Input type="date" className="w-36" value={from} onChange={(e) => setFrom(e.target.value)} /><Input type="date" className="w-36" value={to} onChange={(e) => setTo(e.target.value)} />
      </>} />
      <NewExpense open={open} onClose={() => setOpen(false)} cats={cats.data ?? []} />
      <Dialog open={!!rev} onOpenChange={(o) => !o && setRev(null)} size="sm" title={`Reverse ${rev?.expense_number}`} footer={<Button variant="danger" disabled={reason.length < 3} loading={reverse.isPending} onClick={() => reverse.mutate()}>Reverse</Button>}>
        <Field label="Reason" required><Textarea value={reason} onChange={(e) => setReason(e.target.value)} /></Field>
      </Dialog>
    </div>
  );
}

function NewExpense({ open, onClose, cats }: { open: boolean; onClose: () => void; cats: { id: number; name: string }[] }) {
  const qc = useQueryClient();
  const [f, setF] = useState({ expense_category_id: '' as number | '', expense_date: today(), amount: '', tax_amount: '0', payment_method: 'cash', reference_no: '', description: '' });
  const key = useMemo(() => newIdemKey(), [open]); // eslint-disable-line react-hooks/exhaustive-deps
  const m = useMutation({ mutationFn: () => post<{ message: string }>('/expenses', { ...f, reference_no: f.reference_no || undefined }, key), onSuccess: (r) => { toast.success(r.message); qc.invalidateQueries({ queryKey: ['table'] }); onClose(); }, onError: (e) => toast.error(errMsg(e)) });
  return (
    <Dialog open={open} onOpenChange={(o) => !o && onClose()} size="md" title="Record expense" footer={<Button disabled={!f.expense_category_id || !(Number(f.amount) > 0)} loading={m.isPending} onClick={() => m.mutate()}>Save</Button>}>
      <div className="grid gap-3 sm:grid-cols-2">
        <Field label="Category" required><Select value={f.expense_category_id} onChange={(e) => setF({ ...f, expense_category_id: Number(e.target.value) || '' })} placeholder="Select">{cats.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}</Select></Field>
        <Field label="Date"><Input type="date" max={today()} value={f.expense_date} onChange={(e) => setF({ ...f, expense_date: e.target.value })} /></Field>
        <Field label="Amount (before GST)" required><NumInput value={f.amount} onChange={(e) => setF({ ...f, amount: e.target.value })} /></Field>
        <Field label="GST paid"><NumInput value={f.tax_amount} onChange={(e) => setF({ ...f, tax_amount: e.target.value })} /></Field>
        <Field label="Paid by" hint={f.payment_method === 'cash' ? 'From your open register' : undefined}><Select value={f.payment_method} onChange={(e) => setF({ ...f, payment_method: e.target.value })}><option value="cash">Cash</option><option value="upi">UPI</option><option value="bank">Bank</option><option value="card">Card</option><option value="cheque">Cheque</option></Select></Field>
        <Field label="Reference"><Input value={f.reference_no} onChange={(e) => setF({ ...f, reference_no: e.target.value })} /></Field>
        <Field label="Description" className="sm:col-span-2"><Textarea value={f.description} onChange={(e) => setF({ ...f, description: e.target.value })} /></Field>
      </div>
    </Dialog>
  );
}
