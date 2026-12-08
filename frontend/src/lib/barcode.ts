// Minimal Code 128-B encoder → SVG string (for jewellery tag labels).
const P = [
  '212222', '222122', '222221', '121223', '121322', '131222', '122213', '122312', '132212', '221213', '221312', '231212', '112232', '122132', '122231', '113222', '123122', '123221', '223211', '221132',
  '221231', '213212', '223112', '312131', '311222', '321122', '321221', '312212', '322112', '322211', '212123', '212321', '232121', '111323', '131123', '131321', '112313', '132113', '132311', '211313',
  '231113', '231311', '112133', '112331', '132131', '113123', '113321', '133121', '313121', '211331', '231131', '213113', '213311', '213131', '311123', '311321', '331121', '312113', '312311', '332111',
  '314111', '221411', '431111', '111224', '111422', '121124', '121421', '141122', '141221', '112214', '112412', '122114', '122411', '142112', '142211', '241211', '221114', '413111', '241112', '134111',
  '111242', '121142', '121241', '114212', '124112', '124211', '411212', '421112', '421211', '212141', '214121', '412121', '111143', '111341', '131141', '114113', '114311', '411113', '411311', '113141',
  '114131', '311141', '411131', '211412', '211214', '211232', '2331112',
];

export function code128Svg(text: string, height = 40, module = 1.4): string {
  const codes = [104, ...Array.from(text).map((c) => Math.max(0, Math.min(94, c.charCodeAt(0) - 32)))];
  const check = codes.reduce((s, c, i) => s + c * (i === 0 ? 1 : i), 0) % 103;
  const seq = [...codes, check, 106].map((c) => P[c]).join('');
  let x = 10 * module;
  let bars = '';
  for (let i = 0; i < seq.length; i++) {
    const w = Number(seq[i]) * module;
    if (i % 2 === 0) bars += `<rect x="${x.toFixed(2)}" y="0" width="${w.toFixed(2)}" height="${height}"/>`;
    x += w;
  }
  const width = x + 10 * module;
  return `<svg xmlns="http://www.w3.org/2000/svg" width="${width.toFixed(0)}" height="${height}" viewBox="0 0 ${width.toFixed(2)} ${height}"><rect width="100%" height="100%" fill="#fff"/><g fill="#000">${bars}</g></svg>`;
}

/** Opens a print window with jewellery tag labels. */
export function printLabels(labels: { code: string; line1: string; line2?: string }[]) {
  const w = window.open('', '_blank', 'width=600,height=800');
  if (!w) return;
  const esc = (s: string) => s.replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c]!);
  w.document.write(`<!doctype html><title>Labels</title><style>@page{size:50mm 25mm;margin:0}body{margin:0;font:9px sans-serif}.l{width:50mm;height:25mm;padding:1.5mm;box-sizing:border-box;page-break-after:always;text-align:center}svg{width:46mm;height:9mm}</style>
    ${labels.map((l) => `<div class="l">${code128Svg(l.code)}<div><b>${esc(l.code)}</b></div><div>${esc(l.line1)}</div><div>${esc(l.line2 ?? '')}</div></div>`).join('')}
    <script>window.onload=()=>{window.print()}</script>`);
  w.document.close();
}
