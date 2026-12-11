import { useQuery } from '@tanstack/react-query';
import { useEffect } from 'react';
import { useParams, useSearchParams } from 'react-router-dom';
import { get, post } from '@/lib/api';
import { cn, dateTime, grams, money } from '@/lib/format';

type S = Record<string, any>; // eslint-disable-line @typescript-eslint/no-explicit-any

const words = (n: number): string => {
  const a = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];
  const b = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];
  const two = (x: number) => (x < 20 ? a[x] : `${b[Math.floor(x / 10)]} ${a[x % 10]}`.trim());
  const three = (x: number) => (x >= 100 ? `${a[Math.floor(x / 100)]} Hundred ${two(x % 100)}`.trim() : two(x));
  if (n === 0) return 'Zero';
  const parts: string[] = [];
  const cr = Math.floor(n / 1e7); const l = Math.floor((n % 1e7) / 1e5); const th = Math.floor((n % 1e5) / 1000); const r = n % 1000;
  if (cr) parts.push(`${three(cr)} Crore`); if (l) parts.push(`${two(l)} Lakh`); if (th) parts.push(`${two(th)} Thousand`); if (r) parts.push(three(r));
  return parts.join(' ');
};

/** Printable invoice (A4 / A5 / 80 mm). Statutory fields are always shown. */
export default function InvoicePrint() {
  const { id } = useParams();
  const [sp] = useSearchParams();
  const format = (sp.get('format') ?? 'a4') as 'a4' | 'a5' | 'thermal';
  const q = useQuery({ queryKey: ['sale', id], queryFn: () => get<{ data: S }>(`/sales/${id}`).then((r) => r.data) });
  const s = q.data;
  useEffect(() => {
    if (s && sp.get('auto')) {
      post(`/sales/${s.id}/printed`, { format }).catch(() => null);
      setTimeout(() => window.print(), 300);
    }
  }, [s]); // eslint-disable-line react-hooks/exhaustive-deps
  if (!s) return <div className="p-8 text-sm text-slate-500">Loading invoice…</div>;
  const set = s.invoice_settings ?? {};
  const ta = ['ta', 'en_ta'].includes(set.language);
  const L = (en: string, tm: string) => (ta ? `${en} / ${tm}` : en);
  const thermal = format === 'thermal';
  const c = s.customer_snapshot ?? {};
  const loc = s.location ?? {};
  return (
    <div className={cn('mx-auto bg-white text-[11px] text-slate-900', thermal ? 'w-[80mm] p-2' : format === 'a5' ? 'w-[148mm] p-4' : 'w-[210mm] p-8')}>
      <style>{`@page { size: ${thermal ? '80mm auto' : format === 'a5' ? 'A5' : 'A4'}; margin: ${thermal ? '2mm' : '10mm'}; } body { background: #fff; }`}</style>
      <div className="no-print mb-3 flex gap-2"><button className="rounded bg-emerald-700 px-3 py-1 text-white" onClick={() => window.print()}>Print</button><button className="rounded border px-3 py-1" onClick={() => window.close()}>Close</button></div>
      <div className={cn('flex justify-between gap-4 border-b-2 border-gold-500 pb-2', thermal && 'flex-col text-center')}>
        <div>
          {s.tenant?.logo_path && !thermal && <img src={s.tenant.logo_path} alt="" className="mb-1 h-10" />}
          <div className="text-lg font-bold">{s.tenant?.name}</div>
          <div>{loc.name} – {loc.address} {loc.city} {loc.pincode}</div>
          <div>GSTIN: <b>{loc.gstin ?? s.tenant?.gstin}</b> · Ph: {loc.phone ?? s.tenant?.phone}</div>
        </div>
        <div className={cn(!thermal && 'text-right')}>
          <div className="text-sm font-bold">{s.invoice_number ? 'TAX INVOICE' : 'QUOTATION'}</div>
          <div>{L('Invoice No', 'பில் எண்')}: <b>{s.invoice_number ?? s.quotation_number}</b></div>
          <div>{L('Date', 'தேதி')}: {dateTime(s.finalized_at ?? s.created_at)}</div>
          <div>Place of supply: {s.place_of_supply}</div>
          {s.status === 'cancelled' && <div className="font-bold text-red-600">CANCELLED</div>}
        </div>
      </div>
      <div className="my-2"><b>{L('Customer', 'வாடிக்கையாளர்')}:</b> {c.name} {c.mobile} {c.gstin && <>· GSTIN {c.gstin}</>} {c.address && <div>{c.address}</div>}</div>
      <table className="w-full border-collapse">
        <thead><tr className="border-y border-slate-400 bg-gold-50 text-left">
          <th className="py-1">{L('Item', 'பொருள்')}</th>{!thermal && <th>HSN</th>}<th>Purity</th>{!thermal && <><th className="text-right">Gross</th>{set.show_stone_weight !== false && <th className="text-right">Stone</th>}</>}
          <th className="text-right">{L('Net', 'நிகர')}</th><th className="text-right">Rate</th>{!thermal && <><th className="text-right">Metal</th><th className="text-right">VA</th><th className="text-right">Making</th><th className="text-right">Stone ₹</th><th className="text-right">Disc</th></>}<th className="text-right">Taxable</th>
        </tr></thead>
        <tbody>
          {s.items.map((i: S) => (
            <tr key={i.id} className="border-b border-slate-200 align-top">
              <td className="py-1">{i.item_name}{set.show_hallmark !== false && i.huid && <div className="text-[9px] text-slate-500">HUID {i.huid}</div>}</td>
              {!thermal && <td>{i.hsn_code}</td>}<td>{i.purity_label}</td>
              {!thermal && <><td className="text-right">{grams(i.gross_weight)}</td>{set.show_stone_weight !== false && <td className="text-right">{grams(i.stone_weight)}</td>}</>}
              <td className="text-right">{grams(i.net_weight)}</td><td className="text-right">{money(i.rate, false)}</td>
              {!thermal && <><td className="text-right">{money(i.metal_value, false)}</td><td className="text-right">{money(i.va_amount, false)}</td><td className="text-right">{money(i.making_amount, false)}</td>
                <td className="text-right">{money(Number(i.stone_charge) + Number(i.hallmark_charge) + Number(i.other_charge), false)}</td><td className="text-right">{money(i.discount_amount, false)}</td></>}
              <td className="text-right">{money(i.taxable_amount, false)}</td>
            </tr>
          ))}
        </tbody>
      </table>
      <div className={cn('mt-2 flex gap-4', thermal && 'flex-col')}>
        <div className="flex-1 space-y-2">
          {s.exchanges?.length > 0 && <div className="rounded border border-slate-300 p-1.5"><b>{L('Old jewellery received', 'பழைய நகை')}</b>
            {s.exchanges.map((e: S) => e.items.map((i: S, n: number) => <div key={`${e.id}-${n}`}>{i.description}: {grams(i.recoverable_weight)} @ {Number(i.tested_fineness)} = {money(i.credit_amount)} ({e.exchange_number})</div>))}</div>}
          <div><b>{L('Payments', 'செலுத்தல்')}:</b> {s.payments.map((p: S) => `${p.method.toUpperCase()}${p.direction === 'out' ? ' (refund)' : ''} ${money(p.amount)}`).join(' · ') || '—'}</div>
          <div className="italic">Rupees {words(Math.round(Number(s.invoice_total)))} only</div>
          <div className="whitespace-pre-line text-[10px] text-slate-600">{set.terms}</div>
        </div>
        <table className={cn(thermal ? 'w-full' : 'w-64')}>
          <tbody>
            {[['Taxable value', s.taxable_amount], ...(Number(s.igst_amount) ? [['IGST', s.igst_amount]] : [['CGST', s.cgst_amount], ['SGST', s.sgst_amount]]), ['Round off', s.round_off]].map(([k, v]) => <tr key={k}><td>{k}</td><td className="text-right">{money(v)}</td></tr>)}
            <tr className="border-t border-slate-500 text-sm font-bold"><td>{L('Invoice total', 'மொத்தம்')}</td><td className="text-right">{money(s.invoice_total)}</td></tr>
            {Number(s.exchange_credit) > 0 && <tr><td>Less old gold</td><td className="text-right">−{money(Math.min(Number(s.exchange_credit), Number(s.invoice_total)))}</td></tr>}
            {Number(s.chit_applied) > 0 && <tr><td>Less chit scheme</td><td className="text-right">−{money(s.chit_applied)}</td></tr>}
            {Number(s.advance_applied) > 0 &&<tr><td>Less advance</td><td className="text-right">−{money(s.advance_applied)}</td></tr>}
            <tr className="font-semibold"><td>{L('Net payable', 'செலுத்த வேண்டியது')}</td><td className="text-right">{money(s.net_payable)}</td></tr>
            <tr><td>Paid</td><td className="text-right">{money(s.paid_amount)}</td></tr>
            <tr className="font-semibold"><td>Balance due</td><td className="text-right">{money(s.balance_due)}</td></tr>
          </tbody>
        </table>
      </div>
      <div className={cn('mt-6 flex justify-between', thermal && 'flex-col gap-4 text-center')}>
        <div className="text-[10px] text-slate-600">{set.footer}</div>
        <div className="text-right">For {s.tenant?.name}<br /><br /><br />Authorised Signatory</div>
      </div>
    </div>
  );
}
