import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { CheckCircle2, Clock, Hourglass, ShieldAlert, ShieldCheck, XCircle } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { toast } from 'sonner';
import { errMsg, get, post } from '@/lib/api';
import { ago, cn, dateTime, label, money } from '@/lib/format';
import { Button, Dialog, Field, StatusBadge, Textarea } from './ui';

export type Approval = {
  id: number; type: string; status: string; title: string; reason: string; amount: string | null; payload: Record<string, unknown>;
  location_id: number | null; location?: string; subject_type: string | null; subject_id: number | null; decision_note: string | null;
  decided_at: string | null; expires_at: string | null; created_at: string; requester?: { id: number; name: string }; decider?: { id: number; name: string } | null;
  can_decide: boolean; is_mine: boolean;
};

export const approvalTypeLabel: Record<string, string> = {
  discount: 'Discount', rate_override: 'Rate change', sale_cancel: 'Invoice cancellation', refund: 'Refund', stock_adjustment: 'Stock adjustment',
  stock_count: 'Stock count', stock_transfer: 'Stock transfer', exchange: 'Old metal exchange', purchase: 'Purchase', register_close: 'Cash register closing', exchange_payout: 'Exchange payout',
};

/** Approve / reject with a note (note mandatory for reject). */
export function DecisionDialog({ approval, decision, onClose }: { approval: Approval | null; decision: 'approve' | 'reject' | null; onClose: () => void }) {
  const [note, setNote] = useState('');
  const qc = useQueryClient();
  const m = useMutation({
    mutationFn: () => post<{ message: string }>(`/approvals/${approval!.id}/decide`, { decision, note: note || undefined }),
    onSuccess: (r) => {
      toast.success(r.message);
      qc.invalidateQueries({ queryKey: ['approvals'] });
      qc.invalidateQueries({ queryKey: ['approval-counts'] });
      qc.invalidateQueries({ queryKey: ['table'] });
      setNote('');
      onClose();
    },
    onError: (e) => toast.error(errMsg(e)),
  });
  const reject = decision === 'reject';
  return (
    <Dialog open={!!approval && !!decision} onOpenChange={(o) => !o && onClose()} size="sm"
      title={reject ? 'Reject request' : 'Approve request'} description={approval?.title}
      footer={<>
        <Button variant="ghost" onClick={onClose}>Cancel</Button>
        <Button variant={reject ? 'danger' : 'primary'} loading={m.isPending} disabled={reject && note.trim().length < 2} onClick={() => m.mutate()}
          icon={reject ? <XCircle className="size-4" /> : <CheckCircle2 className="size-4" />}>{reject ? 'Reject' : 'Approve'}</Button>
      </>}>
      {approval && (
        <div className="space-y-3">
          <div className="rounded-md bg-slate-50 p-3 text-sm">
            <div className="text-slate-500">Requested by <b className="text-slate-800">{approval.requester?.name}</b> · {ago(approval.created_at)}</div>
            <div className="mt-1 text-slate-700">“{approval.reason}”</div>
          </div>
          <Field label={reject ? 'Reason for rejection' : 'Note (optional)'} required={reject}>
            <Textarea autoFocus value={note} onChange={(e) => setNote(e.target.value)} placeholder={reject ? 'Tell the requester why…' : 'Add a note for the record'} />
          </Field>
        </div>
      )}
    </Dialog>
  );
}

const typeIcon = (status: string) =>
  status === 'approved' ? <ShieldCheck className="size-5 text-emerald-600" /> : status === 'rejected' ? <XCircle className="size-5 text-red-500" /> : status === 'pending' ? <Hourglass className="size-5 text-amber-500" /> : <Clock className="size-5 text-slate-400" />;

export function ApprovalRow({ a, onDecide, onWithdraw, extra }: { a: Approval; onDecide?: (a: Approval, d: 'approve' | 'reject') => void; onWithdraw?: (a: Approval) => void; extra?: ReactNode }) {
  return (
    <div className={cn('flex flex-col gap-3 px-4 py-3 sm:flex-row sm:items-center', a.status === 'pending' && a.can_decide && 'bg-amber-50/30')}>
      <div className="flex flex-1 items-start gap-3">
        <div className="mt-0.5">{typeIcon(a.status)}</div>
        <div className="min-w-0 flex-1">
          <div className="flex flex-wrap items-center gap-2">
            <span className="text-xs font-semibold uppercase tracking-wide text-slate-500">{approvalTypeLabel[a.type] ?? label(a.type)}</span>
            <StatusBadge status={a.status} />
            {a.location && <span className="text-xs text-slate-400">· {a.location}</span>}
          </div>
          <div className="mt-0.5 font-medium text-slate-900">{a.title}</div>
          <div className="mt-0.5 text-sm text-slate-600">“{a.reason}”</div>
          <div className="mt-1 text-xs text-slate-500">
            {a.requester?.name} · {dateTime(a.created_at)}
            {a.amount && <> · <span className="num">{money(a.amount)}</span></>}
            {a.decider && <> · {a.status} by <b>{a.decider.name}</b>{a.decision_note && <> – “{a.decision_note}”</>}</>}
            {a.status === 'pending' && a.expires_at && <> · expires {dateTime(a.expires_at)}</>}
          </div>
        </div>
      </div>
      <div className="flex shrink-0 gap-2 sm:justify-end">
        {extra}
        {a.can_decide && onDecide && (
          <>
            <Button size="sm" variant="outline" className="border-red-200 text-red-600 hover:bg-red-50" onClick={() => onDecide(a, 'reject')} icon={<XCircle className="size-4" />}>Reject</Button>
            <Button size="sm" onClick={() => onDecide(a, 'approve')} icon={<CheckCircle2 className="size-4" />}>Approve</Button>
          </>
        )}
        {a.is_mine && a.status === 'pending' && onWithdraw && <Button size="sm" variant="ghost" onClick={() => onWithdraw(a)}>Withdraw</Button>}
      </div>
    </div>
  );
}

/** Poll one approval until decided. */
export function useApproval(id: number | null | undefined) {
  return useQuery({
    queryKey: ['approvals', 'one', id],
    queryFn: () => get<{ data: Approval }>(`/approvals/${id}`).then((r) => r.data),
    enabled: !!id,
    refetchInterval: (q) => (q.state.data?.status === 'pending' ? 4000 : false),
  });
}

/** "Request approval" dialog for POS discount / rate-change limits. */
export function RequestApprovalDialog({ open, onClose, type, percent, amount, context, onCreated }: {
  open: boolean; onClose: () => void; type: 'discount' | 'rate_override'; percent: string; amount?: string; context?: Record<string, unknown>; onCreated: (a: Approval) => void;
}) {
  const [reason, setReason] = useState('');
  const m = useMutation({
    mutationFn: () => post<{ data: Approval; message: string }>('/approvals', { type, percent, amount, reason, context }),
    onSuccess: (r) => { toast.success(r.message); onCreated(r.data); setReason(''); onClose(); },
    onError: (e) => toast.error(errMsg(e)),
  });
  return (
    <Dialog open={open} onOpenChange={(o) => !o && onClose()} size="sm" title={type === 'discount' ? 'Request discount approval' : 'Request rate change approval'}
      description={`${type === 'discount' ? 'Discount' : 'Rate change'} of ${percent}%${amount ? ` (${money(amount)})` : ''} is above your limit.`}
      footer={<><Button variant="ghost" onClick={onClose}>Cancel</Button><Button loading={m.isPending} disabled={reason.trim().length < 3} onClick={() => m.mutate()} icon={<ShieldAlert className="size-4" />}>Send request</Button></>}>
      <Field label="Reason" required hint="A manager at this location will see this request instantly.">
        <Textarea autoFocus value={reason} onChange={(e) => setReason(e.target.value)} placeholder="e.g. Regular customer, bulk purchase" />
      </Field>
    </Dialog>
  );
}

/** Inline status chip for a pending/decided approval request. */
export function ApprovalChip({ a }: { a?: Approval | null }) {
  if (!a) return null;
  if (a.status === 'pending') return <span className="inline-flex items-center gap-1.5 rounded-full bg-amber-50 px-2.5 py-1 text-xs font-medium text-amber-700 ring-1 ring-amber-200"><Hourglass className="size-3.5 animate-pulse" />Waiting for manager approval…</span>;
  if (a.status === 'approved') return <span className="inline-flex items-center gap-1.5 rounded-full bg-emerald-50 px-2.5 py-1 text-xs font-medium text-emerald-700 ring-1 ring-emerald-200"><ShieldCheck className="size-3.5" />Approved by {a.decider?.name}</span>;
  return <span className="inline-flex items-center gap-1.5 rounded-full bg-red-50 px-2.5 py-1 text-xs font-medium text-red-700 ring-1 ring-red-200"><XCircle className="size-3.5" />{label(a.status)}{a.decision_note ? `: ${a.decision_note}` : ''}</span>;
}
