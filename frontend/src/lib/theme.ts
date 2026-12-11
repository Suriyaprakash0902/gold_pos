/** Location theme: one brand colour drives every emerald-* shade (see index.css). */
export const DEFAULT_THEME = '#0f7a4a';

export const THEME_PRESETS: { name: string; color: string }[] = [
  { name: 'Emerald', color: '#0f7a4a' },
  { name: 'Royal blue', color: '#1d4ed8' },
  { name: 'Teal', color: '#0f766e' },
  { name: 'Indigo', color: '#4338ca' },
  { name: 'Purple', color: '#7e22ce' },
  { name: 'Maroon', color: '#9f1239' },
  { name: 'Red', color: '#b91c1c' },
  { name: 'Brown', color: '#92400e' },
  { name: 'Slate', color: '#334155' },
];

const KEY = 'swarna-theme';
const HEX = /^#[0-9a-f]{6}$/i;

export const isHexColor = (c?: string | null): c is string => !!c && HEX.test(c);

/** Applies the colour (null = default green) and remembers it so the next load doesn't flash green. */
export function applyTheme(color?: string | null, remember = true) {
  const c = isHexColor(color) ? color : DEFAULT_THEME;
  document.documentElement.style.setProperty('--brand', c);
  document.querySelector('meta[name="theme-color"]')?.setAttribute('content', c);
  try {
    if (remember && c !== DEFAULT_THEME) localStorage.setItem(KEY, c);
    else localStorage.removeItem(KEY);
  } catch { /* storage unavailable */ }
}

/** Called once at startup, before the first render. */
export function applyCachedTheme() {
  try { applyTheme(localStorage.getItem(KEY)); } catch { /* storage unavailable */ }
}
