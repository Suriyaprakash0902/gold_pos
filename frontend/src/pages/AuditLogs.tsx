import { useState } from 'react';
import { DataTable, type Col } from '@/components/DataTable';
import { useDebounced } from '@/components/SearchSelect';
import { Dialog, Input, PageHeader } from '@/components/ui';
import { dateTime, monthStart, today } from '@/lib/format';

type A = { id: number; action: string; entity_type: string | null; entity_id: number | null; actor: { name: string } | null; location: { name: string } | null; old_values: unknown; new_values: unknown; reason: string | null; ip_address: string | null; request_id: string | null; created_at: string };

export default function AuditLogs() {
  const [action, setAction] = useState('');
  const da = useDebounced(action);
  const [from, setFrom] = useState(monthStart());
  const [to, setTo] = useState(today());
  const [view, setView] = useState<A | null>(null);
  const cols: Col<A>[] = [
    { header: 'When', cell: ({ row: { original: r } }) => <span className="text-xs">{dateTime(r.created_at)}</span> },
    { header: 'Who', cell: ({ row: { original: r } }) => r.actor?.name ?? 'system' },
    { header: 'Action', cell: ({ row: { original: r } }) => <code className="text-xs">{r.action}</code> },
    { header: 'Record', cell: ({ row: { original: r } }) => <span className="text-xs">{r.entity_type} {r.entity_id && `#${r.entity_id}`}</span> },
    { header: 'Location', cell: ({ row: { original: r } }) => <span className="text-xs">{r.location?.name}</span> },
    { header: 'Reason', cell: ({ row: { original: r } }) => <span className="text-xs">{r.reason}</span> },
    { header: 'IP', cell: ({ row: { original: r } }) => <span className="text-xs text-slate-500">{r.ip_address}</span> },
  ];
  return (
    <div className="p-4 lg:p-6">
      <PageHeader title="Audit Logs" subtitle="Append-only record of every important action. Sensitive values are redacted." />
      <DataTable<A> endpoint="/audit-logs" columns={cols} params={{ action: da, from, to }} onRowClick={setView} toolbar={<>
        <Input className="w-56" placeholder="Action prefix, e.g. sale." value={action} onChange={(e) => setAction(e.target.value)} />
        <Input type="date" className="w-36" value={from} onChange={(e) => setFrom(e.target.value)} /><Input type="date" className="w-36" value={to} onChange={(e) => setTo(e.target.value)} />
      </>} />
      <Dialog open={!!view} onOpenChange={(o) => !o && setView(null)} size="lg" title={view?.action ?? ''} description={`${view?.actor?.name ?? ''} · ${dateTime(view?.created_at)} · request ${view?.request_id ?? ''}`}>
        <div className="grid gap-3 sm:grid-cols-2">
          <div><div className="label">Before</div><pre className="max-h-80 overflow-auto rounded bg-slate-50 p-2 text-xs">{JSON.stringify(view?.old_values, null, 2)}</pre></div>
          <div><div className="label">After</div><pre className="max-h-80 overflow-auto rounded bg-slate-50 p-2 text-xs">{JSON.stringify(view?.new_values, null, 2)}</pre></div>
        </div>
      </Dialog>
    </div>
  );
}
