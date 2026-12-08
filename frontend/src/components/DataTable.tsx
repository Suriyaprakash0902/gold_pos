import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { flexRender, getCoreRowModel, useReactTable, type ColumnDef } from '@tanstack/react-table';
import { ChevronLeft, ChevronRight, ArrowUpDown } from 'lucide-react';
import { useEffect, useState, type ReactNode } from 'react';
import { get, type Paged } from '@/lib/api';
import { cn } from '@/lib/format';
import { Button, Empty, Skeleton } from './ui';

export type Col<T> = ColumnDef<T, unknown> & { align?: 'right' | 'center'; sortKey?: string };

export function DataTable<T extends { id?: number | string }>({
  endpoint, params, columns, onRowClick, empty, perPage = 25, defaultSort, toolbar, queryKey, footer,
}: {
  endpoint: string; params?: Record<string, unknown>; columns: Col<T>[]; onRowClick?: (row: T) => void; empty?: ReactNode;
  perPage?: number; defaultSort?: string; toolbar?: ReactNode; queryKey?: unknown[]; footer?: (rows: T[]) => ReactNode;
}) {
  const [page, setPage] = useState(1);
  const [sort, setSort] = useState(defaultSort);
  const paramsKey = JSON.stringify(params ?? {});
  useEffect(() => setPage(1), [paramsKey]);

  const q = useQuery({
    queryKey: queryKey ? [...queryKey, paramsKey, page, sort] : ['table', endpoint, paramsKey, page, sort],
    queryFn: () => get<Paged<T>>(endpoint, { ...params, page, per_page: perPage, sort }),
    placeholderData: keepPreviousData,
  });
  const rows = q.data?.data ?? [];
  const table = useReactTable({ data: rows, columns, getCoreRowModel: getCoreRowModel(), manualPagination: true });
  const meta = q.data?.meta;

  return (
    <div className="card overflow-hidden">
      {toolbar && <div className="flex flex-wrap items-center gap-2 border-b border-slate-100 px-3 py-2">{toolbar}</div>}
      <div className="overflow-x-auto">
        <table className="w-full text-sm">
          <thead className="bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
            {table.getHeaderGroups().map((hg) => (
              <tr key={hg.id}>
                {hg.headers.map((h) => {
                  const c = h.column.columnDef as Col<T>;
                  return (
                    <th key={h.id} className={cn('whitespace-nowrap px-3 py-2 font-medium', c.align === 'right' ? 'text-right' : c.align === 'center' ? 'text-center' : 'text-left')}>
                      {c.sortKey ? (
                        <button className="inline-flex items-center gap-1 hover:text-slate-800" onClick={() => setSort(sort === c.sortKey ? `-${c.sortKey}` : c.sortKey)}>
                          {flexRender(c.header, h.getContext())}<ArrowUpDown className="size-3" />
                        </button>
                      ) : flexRender(c.header, h.getContext())}
                    </th>
                  );
                })}
              </tr>
            ))}
          </thead>
          <tbody className="divide-y divide-slate-100">
            {q.isLoading && Array.from({ length: 6 }).map((_, i) => (
              <tr key={i}>{columns.map((_, j) => <td key={j} className="px-3 py-2.5"><Skeleton className="h-4 w-full" /></td>)}</tr>
            ))}
            {!q.isLoading && table.getRowModel().rows.map((r) => (
              <tr key={r.id} onClick={onRowClick ? () => onRowClick(r.original) : undefined}
                className={cn('transition', onRowClick && 'cursor-pointer hover:bg-emerald-50/40', q.isFetching && 'opacity-70')}>
                {r.getVisibleCells().map((cell) => {
                  const c = cell.column.columnDef as Col<T>;
                  return <td key={cell.id} className={cn('px-3 py-2 align-middle', c.align === 'right' && 'num text-right', c.align === 'center' && 'text-center')}>{flexRender(c.cell, cell.getContext())}</td>;
                })}
              </tr>
            ))}
          </tbody>
          {footer && rows.length > 0 && <tfoot className="border-t border-slate-200 bg-slate-50 font-medium">{footer(rows)}</tfoot>}
        </table>
      </div>
      {!q.isLoading && rows.length === 0 && (q.isError ? <Empty title="Could not load" hint={(q.error as Error).message} /> : empty ?? <Empty />)}
      {meta && meta.last_page > 1 && (
        <div className="flex items-center justify-between border-t border-slate-100 px-3 py-2 text-xs text-slate-500">
          <span>{meta.total.toLocaleString('en-IN')} records · page {meta.current_page} of {meta.last_page}</span>
          <div className="flex gap-1">
            <Button size="xs" variant="outline" disabled={page <= 1} onClick={() => setPage(page - 1)} aria-label="Previous page"><ChevronLeft className="size-3.5" /></Button>
            <Button size="xs" variant="outline" disabled={page >= meta.last_page} onClick={() => setPage(page + 1)} aria-label="Next page"><ChevronRight className="size-3.5" /></Button>
          </div>
        </div>
      )}
    </div>
  );
}
