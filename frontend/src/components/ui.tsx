import * as RDialog from '@radix-ui/react-dialog';
import * as RTabs from '@radix-ui/react-tabs';
import { Loader2, X, Inbox } from 'lucide-react';
import { forwardRef, type ButtonHTMLAttributes, type InputHTMLAttributes, type ReactNode, type SelectHTMLAttributes, type TextareaHTMLAttributes } from 'react';
import { cn, label as fmtLabel } from '@/lib/format';

// ---------------------------------------------------------------- Button
type BtnVariant = 'primary' | 'secondary' | 'ghost' | 'danger' | 'gold' | 'outline';
const btnBase = 'inline-flex items-center justify-center gap-1.5 rounded-md font-medium transition select-none disabled:opacity-50 disabled:pointer-events-none focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-1';
const btnV: Record<BtnVariant, string> = {
  primary: 'bg-emerald-700 text-white hover:bg-emerald-800 focus-visible:ring-emerald-600 shadow-sm',
  secondary: 'bg-slate-100 text-slate-800 hover:bg-slate-200 focus-visible:ring-slate-400',
  outline: 'border border-slate-300 bg-white text-slate-700 hover:bg-slate-50 focus-visible:ring-slate-400',
  ghost: 'text-slate-600 hover:bg-slate-100 focus-visible:ring-slate-300',
  danger: 'bg-red-600 text-white hover:bg-red-700 focus-visible:ring-red-500 shadow-sm',
  gold: 'bg-gold-500 text-white hover:bg-gold-600 focus-visible:ring-gold-400 shadow-sm',
};
const btnS = { xs: 'h-7 px-2 text-xs', sm: 'h-8 px-3 text-sm', md: 'h-9 px-4 text-sm', lg: 'h-11 px-5 text-base', xl: 'h-14 px-6 text-lg' };

export const Button = forwardRef<HTMLButtonElement, ButtonHTMLAttributes<HTMLButtonElement> & { variant?: BtnVariant; size?: keyof typeof btnS; loading?: boolean; icon?: ReactNode }>(
  ({ variant = 'primary', size = 'md', loading, icon, className, children, disabled, ...p }, ref) => (
    <button ref={ref} className={cn(btnBase, btnV[variant], btnS[size], className)} disabled={disabled || loading} {...p}>
      {loading ? <Loader2 className="size-4 animate-spin" /> : icon}
      {children}
    </button>
  ),
);

// ---------------------------------------------------------------- Inputs
export const Input = forwardRef<HTMLInputElement, InputHTMLAttributes<HTMLInputElement> & { invalid?: boolean }>(({ className, invalid, ...p }, ref) => (
  <input ref={ref} aria-invalid={invalid || undefined} className={cn('input', className)} {...p} />
));
export const NumInput = forwardRef<HTMLInputElement, InputHTMLAttributes<HTMLInputElement> & { invalid?: boolean; suffix?: string }>(({ className, invalid, suffix, ...p }, ref) => (
  <div className="relative">
    <input ref={ref} inputMode="decimal" autoComplete="off" aria-invalid={invalid || undefined} className={cn('input num text-right', suffix && 'pr-8', className)}
      onFocus={(e) => e.currentTarget.select()} {...p} />
    {suffix && <span className="pointer-events-none absolute inset-y-0 right-2 flex items-center text-xs text-slate-400">{suffix}</span>}
  </div>
));
export const Select = forwardRef<HTMLSelectElement, SelectHTMLAttributes<HTMLSelectElement> & { invalid?: boolean; placeholder?: string }>(({ className, invalid, placeholder, children, ...p }, ref) => (
  <select ref={ref} aria-invalid={invalid || undefined} className={cn('input pr-7', className)} {...p}>
    {placeholder !== undefined && <option value="">{placeholder}</option>}
    {children}
  </select>
));
export const Textarea = forwardRef<HTMLTextAreaElement, TextareaHTMLAttributes<HTMLTextAreaElement>>(({ className, ...p }, ref) => (
  <textarea ref={ref} className={cn('input min-h-[72px]', className)} {...p} />
));

export function Field({ label, error, hint, children, className, required }: { label?: ReactNode; error?: string; hint?: ReactNode; children: ReactNode; className?: string; required?: boolean }) {
  return (
    <label className={cn('block', className)}>
      {label && <span className="label">{label}{required && <span className="text-red-500"> *</span>}</span>}
      {children}
      {error ? <span className="mt-1 block text-xs text-red-600">{error}</span> : hint ? <span className="mt-1 block text-xs text-slate-500">{hint}</span> : null}
    </label>
  );
}

export function Toggle({ checked, onChange, label, disabled }: { checked: boolean; onChange: (v: boolean) => void; label?: ReactNode; disabled?: boolean }) {
  return (
    <label className={cn('inline-flex cursor-pointer items-center gap-2 text-sm', disabled && 'opacity-50')}>
      <button type="button" role="switch" aria-checked={checked} disabled={disabled} onClick={() => onChange(!checked)}
        className={cn('relative h-5 w-9 rounded-full transition', checked ? 'bg-emerald-600' : 'bg-slate-300')}>
        <span className={cn('absolute top-0.5 size-4 rounded-full bg-white shadow transition', checked ? 'left-4.5' : 'left-0.5')} />
      </button>
      {label}
    </label>
  );
}

export function Segmented<T extends string>({ value, onChange, options, size = 'md', className }: { value: T; onChange: (v: T) => void; options: { value: T; label: ReactNode; className?: string }[]; size?: 'sm' | 'md' | 'lg'; className?: string }) {
  return (
    <div role="radiogroup" className={cn('inline-flex rounded-lg bg-slate-100 p-0.5', className)}>
      {options.map((o) => (
        <button key={o.value} type="button" role="radio" aria-checked={value === o.value} onClick={() => onChange(o.value)}
          className={cn('rounded-md font-medium transition', size === 'lg' ? 'px-5 py-2 text-base' : size === 'sm' ? 'px-2.5 py-1 text-xs' : 'px-3.5 py-1.5 text-sm',
            value === o.value ? cn('bg-white shadow-sm text-slate-900', o.className) : 'text-slate-500 hover:text-slate-800')}>
          {o.label}
        </button>
      ))}
    </div>
  );
}

// ---------------------------------------------------------------- Layout bits
export function Card({ title, actions, children, className, bodyClass }: { title?: ReactNode; actions?: ReactNode; children: ReactNode; className?: string; bodyClass?: string }) {
  return (
    <section className={cn('card', className)}>
      {(title || actions) && (
        <header className="flex items-center justify-between gap-2 border-b border-slate-100 px-4 py-2.5">
          <h3 className="text-sm font-semibold text-slate-800">{title}</h3>
          <div className="flex items-center gap-2">{actions}</div>
        </header>
      )}
      <div className={cn('p-4', bodyClass)}>{children}</div>
    </section>
  );
}

export function PageHeader({ title, subtitle, actions, back }: { title: ReactNode; subtitle?: ReactNode; actions?: ReactNode; back?: ReactNode }) {
  return (
    <div className="mb-4 flex flex-wrap items-end justify-between gap-3">
      <div>
        {back}
        <h1 className="text-xl font-semibold tracking-tight text-slate-900">{title}</h1>
        {subtitle && <p className="mt-0.5 text-sm text-slate-500">{subtitle}</p>}
      </div>
      <div className="flex flex-wrap items-center gap-2">{actions}</div>
    </div>
  );
}

export function Stat({ label, value, hint, tone = 'default', icon }: { label: string; value: ReactNode; hint?: ReactNode; tone?: 'default' | 'gold' | 'emerald' | 'silver' | 'red'; icon?: ReactNode }) {
  const tones = { default: '', gold: 'border-l-4 border-l-gold-400', emerald: 'border-l-4 border-l-emerald-600', silver: 'border-l-4 border-l-silver-400', red: 'border-l-4 border-l-red-500' };
  return (
    <div className={cn('card px-4 py-3', tones[tone])}>
      <div className="flex items-center justify-between text-xs font-medium uppercase tracking-wide text-slate-500">{label}{icon}</div>
      <div className="num mt-1 text-xl font-semibold text-slate-900">{value}</div>
      {hint && <div className="mt-0.5 text-xs text-slate-500">{hint}</div>}
    </div>
  );
}

export function Skeleton({ className }: { className?: string }) {
  return <div className={cn('animate-pulse rounded bg-slate-200/70', className)} />;
}

export function Empty({ title = 'Nothing here yet', hint, action, icon }: { title?: string; hint?: ReactNode; action?: ReactNode; icon?: ReactNode }) {
  return (
    <div className="flex flex-col items-center justify-center gap-2 py-12 text-center">
      <div className="rounded-full bg-slate-100 p-3 text-slate-400">{icon ?? <Inbox className="size-6" />}</div>
      <div className="text-sm font-medium text-slate-700">{title}</div>
      {hint && <div className="max-w-sm text-sm text-slate-500">{hint}</div>}
      {action}
    </div>
  );
}

const statusTone: Record<string, string> = {
  pending: 'bg-amber-50 text-amber-700 ring-amber-200', pending_approval: 'bg-amber-50 text-amber-700 ring-amber-200', requested: 'bg-amber-50 text-amber-700 ring-amber-200',
  closing_pending: 'bg-amber-50 text-amber-700 ring-amber-200', held: 'bg-amber-50 text-amber-700 ring-amber-200', pending_inspection: 'bg-amber-50 text-amber-700 ring-amber-200',
  approved: 'bg-emerald-50 text-emerald-700 ring-emerald-200', finalized: 'bg-emerald-50 text-emerald-700 ring-emerald-200', completed: 'bg-emerald-50 text-emerald-700 ring-emerald-200',
  active: 'bg-emerald-50 text-emerald-700 ring-emerald-200', in_stock: 'bg-emerald-50 text-emerald-700 ring-emerald-200', settled: 'bg-emerald-50 text-emerald-700 ring-emerald-200',
  closed: 'bg-slate-100 text-slate-600 ring-slate-200', open: 'bg-sky-50 text-sky-700 ring-sky-200', in_transit: 'bg-sky-50 text-sky-700 ring-sky-200', ordered: 'bg-sky-50 text-sky-700 ring-sky-200',
  quotation: 'bg-violet-50 text-violet-700 ring-violet-200', draft: 'bg-slate-100 text-slate-600 ring-slate-200', posted: 'bg-emerald-50 text-emerald-700 ring-emerald-200',
  rejected: 'bg-red-50 text-red-700 ring-red-200', cancelled: 'bg-red-50 text-red-700 ring-red-200', suspended: 'bg-red-50 text-red-700 ring-red-200', reversed: 'bg-red-50 text-red-700 ring-red-200',
  expired: 'bg-slate-100 text-slate-500 ring-slate-200', sold: 'bg-slate-100 text-slate-600 ring-slate-200', damaged: 'bg-red-50 text-red-700 ring-red-200',
  partially_returned: 'bg-orange-50 text-orange-700 ring-orange-200', returned: 'bg-orange-50 text-orange-700 ring-orange-200', converted: 'bg-slate-100 text-slate-500 ring-slate-200',
  tested: 'bg-sky-50 text-sky-700 ring-sky-200', received: 'bg-sky-50 text-sky-700 ring-sky-200', sent_for_melting: 'bg-orange-50 text-orange-700 ring-orange-200', refined: 'bg-emerald-50 text-emerald-700 ring-emerald-200',
};
export function StatusBadge({ status, className }: { status?: string | null; className?: string }) {
  if (!status) return null;
  return <span className={cn('inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium ring-1 ring-inset', statusTone[status] ?? 'bg-slate-100 text-slate-600 ring-slate-200', className)}>{fmtLabel(status)}</span>;
}
export function Badge({ children, tone = 'slate', className }: { children: ReactNode; tone?: 'slate' | 'gold' | 'emerald' | 'red' | 'sky' | 'silver'; className?: string }) {
  const t = { slate: 'bg-slate-100 text-slate-700', gold: 'bg-gold-100 text-gold-700', emerald: 'bg-emerald-50 text-emerald-700', red: 'bg-red-50 text-red-700', sky: 'bg-sky-50 text-sky-700', silver: 'bg-silver-100 text-silver-600' };
  return <span className={cn('inline-flex items-center rounded px-1.5 py-0.5 text-xs font-medium', t[tone], className)}>{children}</span>;
}
export const Kbd = ({ children }: { children: ReactNode }) => <kbd className="rounded border border-slate-300 bg-slate-50 px-1 font-mono text-[10px] text-slate-500">{children}</kbd>;

// ---------------------------------------------------------------- Dialog
export function Dialog({ open, onOpenChange, title, description, children, footer, size = 'md' }: { open: boolean; onOpenChange: (o: boolean) => void; title: ReactNode; description?: ReactNode; children?: ReactNode; footer?: ReactNode; size?: 'sm' | 'md' | 'lg' | 'xl' }) {
  const w = { sm: 'max-w-sm', md: 'max-w-lg', lg: 'max-w-3xl', xl: 'max-w-5xl' }[size];
  return (
    <RDialog.Root open={open} onOpenChange={onOpenChange}>
      <RDialog.Portal>
        <RDialog.Overlay className="fixed inset-0 z-40 bg-slate-900/40 backdrop-blur-[1px]" />
        <RDialog.Content className={cn('fixed left-1/2 top-[8vh] z-50 flex max-h-[84vh] w-[calc(100%-2rem)] -translate-x-1/2 flex-col rounded-xl bg-white shadow-xl outline-none', w)}>
          <div className="flex items-start justify-between gap-4 border-b border-slate-100 px-5 py-3.5">
            <div>
              <RDialog.Title className="text-base font-semibold text-slate-900">{title}</RDialog.Title>
              {description ? <RDialog.Description className="mt-0.5 text-sm text-slate-500">{description}</RDialog.Description> : <RDialog.Description className="sr-only">{String(title)}</RDialog.Description>}
            </div>
            <RDialog.Close className="rounded p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-600" aria-label="Close"><X className="size-4" /></RDialog.Close>
          </div>
          <div className="overflow-y-auto px-5 py-4">{children}</div>
          {footer && <div className="flex justify-end gap-2 border-t border-slate-100 px-5 py-3">{footer}</div>}
        </RDialog.Content>
      </RDialog.Portal>
    </RDialog.Root>
  );
}

// ---------------------------------------------------------------- Tabs
export function Tabs({ value, onValueChange, tabs, children }: { value: string; onValueChange: (v: string) => void; tabs: { value: string; label: ReactNode }[]; children?: ReactNode }) {
  return (
    <RTabs.Root value={value} onValueChange={onValueChange}>
      <RTabs.List className="mb-4 flex gap-1 overflow-x-auto border-b border-slate-200">
        {tabs.map((t) => (
          <RTabs.Trigger key={t.value} value={t.value}
            className="-mb-px whitespace-nowrap border-b-2 border-transparent px-3 py-2 text-sm font-medium text-slate-500 hover:text-slate-800 data-[state=active]:border-emerald-700 data-[state=active]:text-emerald-800">
            {t.label}
          </RTabs.Trigger>
        ))}
      </RTabs.List>
      {children}
    </RTabs.Root>
  );
}

export function KV({ items, cols = 2 }: { items: [ReactNode, ReactNode][]; cols?: 2 | 3 | 4 }) {
  return (
    <dl className={cn('grid gap-x-6 gap-y-2 text-sm', { 2: 'sm:grid-cols-2', 3: 'sm:grid-cols-3', 4: 'sm:grid-cols-4' }[cols])}>
      {items.map(([k, v], i) => (
        <div key={i} className="flex justify-between gap-3 border-b border-dashed border-slate-100 py-1">
          <dt className="text-slate-500">{k}</dt>
          <dd className="num text-right font-medium text-slate-800">{v}</dd>
        </div>
      ))}
    </dl>
  );
}
