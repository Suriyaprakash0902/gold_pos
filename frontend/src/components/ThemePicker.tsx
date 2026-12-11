import { Check } from 'lucide-react';
import { useEffect, useRef } from 'react';
import { DEFAULT_THEME, THEME_PRESETS, isHexColor } from '@/lib/theme';

/** Preset swatches plus a custom colour input. Value null = default green. */
export function ThemePicker({ value, onChange, compact }: { value?: string | null; onChange: (c: string | null) => void; compact?: boolean }) {
  const cur = (isHexColor(value) ? value : DEFAULT_THEME).toLowerCase();
  const sz = compact ? 'size-5' : 'size-7';
  return (
    <div className="flex flex-wrap items-center gap-1.5">
      {THEME_PRESETS.map((p) => (
        <button key={p.color} type="button" title={p.name} aria-label={`Theme ${p.name}`} onClick={() => onChange(p.color === DEFAULT_THEME ? null : p.color)}
          className={`${sz} grid place-items-center rounded-full ring-offset-1 transition hover:scale-110 ${cur === p.color ? 'ring-2 ring-slate-500' : ''}`} style={{ background: p.color }}>
          {cur === p.color && <Check className="size-3.5 text-white" />}
        </button>
      ))}
      <label title="Custom colour" className={`${sz} relative cursor-pointer overflow-hidden rounded-full border border-dashed border-slate-400`}
        style={THEME_PRESETS.some((p) => p.color === cur) ? undefined : { background: cur, borderStyle: 'solid' }}>
        <CustomColor value={cur} onCommit={onChange} />
        {THEME_PRESETS.some((p) => p.color === cur) && <span className="grid h-full place-items-center text-xs leading-none text-slate-500">+</span>}
      </label>
      {!compact && <code className="ml-1 text-xs text-slate-500">{cur}</code>}
    </div>
  );
}

/** React's onChange fires while dragging; commit only on the native "change" (picker closed). */
function CustomColor({ value, onCommit }: { value: string; onCommit: (c: string) => void }) {
  const ref = useRef<HTMLInputElement>(null);
  const cb = useRef(onCommit);
  cb.current = onCommit;
  useEffect(() => {
    const el = ref.current;
    if (!el) return;
    el.value = value;
    const h = () => cb.current(el.value.toLowerCase());
    el.addEventListener('change', h);
    return () => el.removeEventListener('change', h);
  }, [value]);
  return <input ref={ref} type="color" className="absolute inset-0 cursor-pointer opacity-0" defaultValue={value} />;
}

export const ThemeDot = ({ color }: { color?: string | null }) => (
  <span className="inline-block size-3 rounded-full align-middle ring-1 ring-black/10" style={{ background: isHexColor(color) ? color : DEFAULT_THEME }} />
);
