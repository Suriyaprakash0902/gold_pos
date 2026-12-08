import * as Popover from '@radix-ui/react-popover';
import { useQuery } from '@tanstack/react-query';
import { ChevronsUpDown, Loader2, Plus, Search, X } from 'lucide-react';
import { useEffect, useRef, useState, type ReactNode } from 'react';
import { get, type Paged } from '@/lib/api';
import { cn } from '@/lib/format';

export function useDebounced<T>(value: T, ms = 250) {
  const [v, setV] = useState(value);
  useEffect(() => {
    const t = setTimeout(() => setV(value), ms);
    return () => clearTimeout(t);
  }, [value, ms]);
  return v;
}

/** Async searchable dropdown (server-side search – never loads whole lists). */
export function SearchSelect<T extends { id: number }>({
  endpoint, value, onChange, render, renderSelected, placeholder = 'Search…', params, onCreate, createLabel, className, autoFocus, clearable = true, invalid,
}: {
  endpoint: string; value: T | null; onChange: (v: T | null) => void; render: (item: T) => ReactNode; renderSelected?: (item: T) => ReactNode;
  placeholder?: string; params?: Record<string, unknown>; onCreate?: (q: string) => void; createLabel?: string; className?: string; autoFocus?: boolean; clearable?: boolean; invalid?: boolean;
}) {
  const [open, setOpen] = useState(false);
  const [q, setQ] = useState('');
  const dq = useDebounced(q);
  const [active, setActive] = useState(0);
  const triggerRef = useRef<HTMLButtonElement>(null);
  const res = useQuery({
    queryKey: ['search', endpoint, dq, JSON.stringify(params ?? {})],
    queryFn: () => get<Paged<T>>(endpoint, { q: dq, per_page: 12, ...params }),
    enabled: open,
    staleTime: 15_000,
  });
  const items = res.data?.data ?? [];
  useEffect(() => setActive(0), [dq]);
  useEffect(() => { if (autoFocus) triggerRef.current?.focus(); }, [autoFocus]);

  const pick = (it: T) => { onChange(it); setOpen(false); setQ(''); setTimeout(() => triggerRef.current?.focus(), 0); };

  return (
    <Popover.Root open={open} onOpenChange={setOpen}>
      <Popover.Trigger asChild>
        <button ref={triggerRef} type="button" aria-invalid={invalid || undefined}
          className={cn('input flex items-center justify-between gap-2 text-left', !value && 'text-slate-400', className)}>
          <span className="truncate">{value ? (renderSelected ?? render)(value) : placeholder}</span>
          <span className="flex items-center gap-1">
            {value && clearable && (
              <span role="button" tabIndex={-1} aria-label="Clear" onClick={(e) => { e.stopPropagation(); onChange(null); }} className="rounded p-0.5 text-slate-400 hover:bg-slate-100"><X className="size-3.5" /></span>
            )}
            <ChevronsUpDown className="size-3.5 text-slate-400" />
          </span>
        </button>
      </Popover.Trigger>
      <Popover.Portal>
        <Popover.Content align="start" sideOffset={4} className="z-50 w-[var(--radix-popover-trigger-width)] min-w-72 rounded-lg border border-slate-200 bg-white p-1 shadow-lg">
          <div className="flex items-center gap-2 border-b border-slate-100 px-2 pb-1">
            <Search className="size-4 text-slate-400" />
            <input autoFocus value={q} onChange={(e) => setQ(e.target.value)} placeholder={placeholder}
              className="h-8 w-full bg-transparent text-sm outline-none"
              onKeyDown={(e) => {
                if (e.key === 'ArrowDown') { e.preventDefault(); setActive((a) => Math.min(a + 1, items.length - 1)); }
                if (e.key === 'ArrowUp') { e.preventDefault(); setActive((a) => Math.max(a - 1, 0)); }
                if (e.key === 'Enter') { e.preventDefault(); if (items[active]) pick(items[active]); else if (onCreate && q) { onCreate(q); setOpen(false); } }
              }} />
            {res.isFetching && <Loader2 className="size-4 animate-spin text-slate-400" />}
          </div>
          <ul className="max-h-72 overflow-y-auto py-1" role="listbox">
            {items.map((it, i) => (
              <li key={it.id} role="option" aria-selected={i === active} onMouseEnter={() => setActive(i)} onClick={() => pick(it)}
                className={cn('cursor-pointer rounded px-2 py-1.5 text-sm', i === active ? 'bg-emerald-50 text-emerald-900' : 'text-slate-700')}>
                {render(it)}
              </li>
            ))}
            {!res.isFetching && items.length === 0 && <li className="px-2 py-3 text-center text-sm text-slate-400">No matches</li>}
          </ul>
          {onCreate && (
            <button type="button" onClick={() => { onCreate(q); setOpen(false); }} className="flex w-full items-center gap-1.5 border-t border-slate-100 px-2 py-2 text-sm font-medium text-emerald-700 hover:bg-emerald-50">
              <Plus className="size-4" />{createLabel ?? 'Add new'}{q && <span className="text-slate-500">“{q}”</span>}
            </button>
          )}
        </Popover.Content>
      </Popover.Portal>
    </Popover.Root>
  );
}
