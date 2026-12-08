import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { ClipboardCheck } from 'lucide-react';
import { useState } from 'react';
import { useNavigate, useSearchParams } from 'react-router-dom';
import { toast } from 'sonner';
import { ApprovalRow, approvalTypeLabel, DecisionDialog, type Approval } from '@/components/approvals';
import { Button, Empty, PageHeader, Select, Skeleton, Tabs } from '@/components/ui';
import { errMsg, get, post, type Paged } from '@/lib/api';
import { useApprovalCounts } from '@/lib/hooks';
import { useCan } from '@/store/session';

export default function Approvals() {
  const [sp, setSp] = useSearchParams();
  const can = useCan();
  const nav = useNavigate();
  const qc = useQueryClient();
  const counts = useApprovalCounts();
  const box = sp.get('box') ?? 'inbox';
  const [type, setType] = useState('');
  const [status, setStatus] = useState('');
  const [decide, setDecide] = useState<{ a: Approval; d: 'approve' | 'reject' } | null>(null);
  const q = useQuery({
    queryKey: ['approvals', box, type, status],
    queryFn: () => get<Paged<Approval>>('/approvals', { box, type, status, per_page: 50 }),
    refetchInterval: 15_000,
  });
  const withdraw = useMutation({
    mutationFn: (a: Approval) => post<{ message: string }>(`/approvals/${a.id}/cancel`),
    onSuccess: (r) => { toast.success(r.message); qc.invalidateQueries({ queryKey: ['approvals'] }); qc.invalidateQueries({ queryKey: ['approval-counts'] }); },
    onError: (e) => toast.error(errMsg(e)),
  });

  /** Where the requester completes a token-type approval. */
  const useNow = (a: Approval) => {
    if (a.type === 'discount' || a.type === 'rate_override') return <Button size="sm" variant="gold" onClick={() => nav('/pos')}>Go to billing</Button>;
    if ((a.type === 'sale_cancel' || a.type === 'refund') && a.payload?.sale_id) return <Button size="sm" variant="gold" onClick={() => nav(`/sales/${a.payload.sale_id}?approval=${a.id}&action=${a.type}`)}>Complete now</Button>;
    return null;
  };

  return (
    <div className="mx-auto max-w-5xl p-4 lg:p-6">
      <PageHeader title="Approvals" subtitle="Requests that need a manager's decision – discounts, rate changes, cancellations, refunds, stock and cash." />
      <Tabs value={box} onValueChange={(v) => { sp.set('box', v); setSp(sp); }} tabs={[
        { value: 'inbox', label: <>Waiting for me {counts.data?.inbox ? <span className="ml-1 rounded-full bg-amber-500 px-1.5 text-xs text-white">{counts.data.inbox}</span> : null}</> },
        { value: 'mine', label: <>My requests {counts.data?.ready_to_use ? <span className="ml-1 rounded-full bg-emerald-600 px-1.5 text-xs text-white">{counts.data.ready_to_use} ready</span> : null}</> },
        ...(can('approvals.view') ? [{ value: 'all', label: 'History' }] : []),
      ]} />
      <div className="mb-3 flex flex-wrap gap-2">
        <Select className="w-48" value={type} onChange={(e) => setType(e.target.value)} placeholder="All types">{Object.entries(approvalTypeLabel).map(([k, v]) => <option key={k} value={k}>{v}</option>)}</Select>
        {box !== 'inbox' && <Select className="w-40" value={status} onChange={(e) => setStatus(e.target.value)} placeholder="Any status">{['pending', 'approved', 'rejected', 'cancelled', 'expired'].map((s) => <option key={s} value={s}>{s}</option>)}</Select>}
      </div>
      <div className="card divide-y divide-slate-100">
        {q.isLoading && Array.from({ length: 3 }).map((_, i) => <div key={i} className="p-4"><Skeleton className="h-14" /></div>)}
        {(q.data?.data ?? []).map((a) => (
          <ApprovalRow key={a.id} a={a} onDecide={(x, d) => setDecide({ a: x, d })} onWithdraw={(x) => withdraw.mutate(x)}
            extra={a.is_mine && a.status === 'approved' && !a.payload?.consumed_at ? useNow(a) : undefined} />
        ))}
        {!q.isLoading && !q.data?.data.length && <Empty icon={<ClipboardCheck className="size-6" />} title={box === 'inbox' ? 'Nothing waiting for you' : 'No requests'} hint={box === 'inbox' ? 'New requests from your team appear here automatically.' : undefined} />}
      </div>
      <DecisionDialog approval={decide?.a ?? null} decision={decide?.d ?? null} onClose={() => setDecide(null)} />
    </div>
  );
}
