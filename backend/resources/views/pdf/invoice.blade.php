@php
    $t = $s['tenant'] ?? [];
    $loc = $s['location'] ?? [];
    $c = $s['customer_snapshot'] ?? [];
    $set = $s['invoice_settings'] ?? [];
    $ta = in_array($set['language'] ?? 'en', ['ta', 'en_ta'], true);
    $L = fn ($en, $tm) => $ta ? $en.' / '.$tm : $en;
    $thermal = $format === 'thermal';
    $m = fn ($v) => number_format((float) $v, 2);
    $title = $s['invoice_number'] ? 'TAX INVOICE' : 'QUOTATION';
@endphp
<!doctype html>
<html><head><meta charset="utf-8">
<style>
    * { font-family: DejaVu Sans, sans-serif; }
    body { font-size: {{ $thermal ? '8px' : '9.5px' }}; color: #111; margin: 0; }
    h1 { font-size: {{ $thermal ? '12px' : '16px' }}; margin: 0; }
    table { width: 100%; border-collapse: collapse; }
    th, td { padding: 3px 4px; vertical-align: top; }
    .items th { background: #f3f0e6; border-bottom: 1px solid #999; text-align: left; font-size: 8.5px; }
    .items td { border-bottom: 1px solid #e5e5e5; }
    .r { text-align: right; } .c { text-align: center; }
    .muted { color: #555; } .b { font-weight: bold; }
    .box { border: 1px solid #bbb; padding: 6px; }
    .tot td { padding: 2px 4px; }
    .grand { font-size: 12px; font-weight: bold; border-top: 1px solid #333; }
</style></head>
<body>
<table>
    <tr>
        <td style="width:65%">
            <h1>{{ $t['name'] ?? '' }}</h1>
            <div class="muted">{{ $t['legal_name'] ?? '' }}</div>
            <div>{{ $loc['name'] ?? '' }} — {{ $loc['address'] ?? '' }} {{ $loc['city'] ?? '' }} {{ $loc['pincode'] ?? '' }}</div>
            <div>GSTIN: <b>{{ $loc['gstin'] ?? ($t['gstin'] ?? '') }}</b> &nbsp; Ph: {{ $loc['phone'] ?? ($t['phone'] ?? '') }}</div>
        </td>
        <td class="r">
            <div class="b" style="font-size:12px">{{ $title }}</div>
            <div>{{ $L('Invoice No', 'பில் எண்') }}: <b>{{ $s['invoice_number'] ?? $s['quotation_number'] }}</b></div>
            <div>{{ $L('Date', 'தேதி') }}: {{ \Carbon\Carbon::parse($s['finalized_at'] ?? $s['created_at'])->setTimezone('Asia/Kolkata')->format('d-m-Y h:i A') }}</div>
            <div>Place of supply: {{ $s['place_of_supply'] ?? '' }}</div>
            @if($s['status'] === 'cancelled')<div class="b" style="color:#b00">CANCELLED</div>@endif
        </td>
    </tr>
</table>
<div class="box" style="margin:6px 0">
    <b>{{ $L('Customer', 'வாடிக்கையாளர்') }}:</b> {{ $c['name'] ?? 'Walk-in' }} &nbsp; {{ $c['mobile'] ?? '' }}
    @if(!empty($c['gstin'])) &nbsp; GSTIN: {{ $c['gstin'] }} @endif
    @if(!empty($c['address']))<br>{{ $c['address'] }}@endif
</div>
<table class="items">
    <thead><tr>
        <th>#</th><th>{{ $L('Item', 'பொருள்') }}</th><th>HSN</th><th>Purity</th>
        @unless($thermal)<th class="r">Gross</th>@if($set['show_stone_weight'] ?? true)<th class="r">Stone</th>@endif @endunless
        <th class="r">{{ $L('Net wt', 'நிகர எடை') }}</th><th class="r">Rate/g</th>
        @unless($thermal)<th class="r">Metal</th><th class="r">VA</th><th class="r">Making</th><th class="r">Stone ₹</th><th class="r">Disc</th>@endunless
        <th class="r">Taxable</th>
    </tr></thead>
    <tbody>
    @foreach($s['items'] as $i)
        <tr>
            <td>{{ $i['line_no'] }}</td>
            <td>{{ $i['item_name'] }}@if(($set['show_hallmark'] ?? true) && $i['huid'])<br><span class="muted">HUID {{ $i['huid'] }}</span>@endif</td>
            <td>{{ $i['hsn_code'] }}</td><td>{{ $i['purity_label'] }}</td>
            @unless($thermal)<td class="r">{{ $i['gross_weight'] }}</td>@if($set['show_stone_weight'] ?? true)<td class="r">{{ $i['stone_weight'] }}</td>@endif @endunless
            <td class="r">{{ $i['net_weight'] }}</td><td class="r">{{ $m($i['rate']) }}</td>
            @unless($thermal)<td class="r">{{ $m($i['metal_value']) }}</td><td class="r">{{ $m($i['va_amount']) }}@if((float)$i['va_weight']>0)<br><span class="muted">{{ $i['va_weight'] }}g</span>@endif</td>
            <td class="r">{{ $m($i['making_amount']) }}</td><td class="r">{{ $m(bcadd($i['stone_charge'], bcadd($i['hallmark_charge'], $i['other_charge'], 2), 2)) }}</td><td class="r">{{ $m($i['discount_amount']) }}</td>@endunless
            <td class="r">{{ $m($i['taxable_amount']) }}</td>
        </tr>
    @endforeach
    </tbody>
</table>
<table style="margin-top:6px"><tr>
    <td style="width:55%">
        @if(count($exchange))
            <div class="box"><b>{{ $L('Old jewellery exchange', 'பழைய நகை மாற்று') }}</b>
            @foreach($exchange as $ex) @foreach($ex->items as $ei)
                <div>{{ $ei->description }} — {{ $ei->recoverable_weight }} g @ {{ rtrim(rtrim($ei->tested_fineness,'0'),'.') }} fineness = ₹{{ $m($ei->credit_amount) }}</div>
            @endforeach <div class="muted">Receipt: {{ $ex->exchange_number }}</div> @endforeach
            </div>
        @endif
        <div style="margin-top:6px"><b>{{ $L('Payments', 'செலுத்தல்') }}</b>
            @foreach($s['payments'] as $p)<div>{{ strtoupper($p['method']) }} {{ $p['direction']==='out'?'(refund)':'' }} ₹{{ $m($p['amount']) }} {{ $p['reference_no'] ? '· '.$p['reference_no'] : '' }}</div>@endforeach
        </div>
        <div class="muted" style="margin-top:8px;white-space:pre-line">{{ $set['terms'] ?? '' }}</div>
    </td>
    <td>
        <table class="tot">
            <tr><td>Gross amount</td><td class="r">{{ $m($s['gross_amount']) }}</td></tr>
            <tr><td>Discount</td><td class="r">- {{ $m($s['discount_amount']) }}</td></tr>
            <tr><td class="b">Taxable amount</td><td class="r b">{{ $m($s['taxable_amount']) }}</td></tr>
            @if((float)$s['igst_amount'] > 0)
                <tr><td>IGST</td><td class="r">{{ $m($s['igst_amount']) }}</td></tr>
            @else
                <tr><td>CGST</td><td class="r">{{ $m($s['cgst_amount']) }}</td></tr>
                <tr><td>SGST</td><td class="r">{{ $m($s['sgst_amount']) }}</td></tr>
            @endif
            <tr><td>Round off</td><td class="r">{{ $m($s['round_off']) }}</td></tr>
            <tr class="grand"><td>{{ $L('Invoice total', 'மொத்தம்') }}</td><td class="r">₹ {{ $m($s['invoice_total']) }}</td></tr>
            @if((float)$s['exchange_credit'] > 0)<tr><td>Less: old jewellery credit</td><td class="r">- {{ $m(min((float)$s['exchange_credit'], (float)$s['invoice_total'])) }}</td></tr>@endif
            @if((float)($s['chit_applied'] ?? 0) > 0)<tr><td>Less: chit scheme redeemed</td><td class="r">- {{ $m($s['chit_applied']) }}</td></tr>@endif
            @if((float)$s['advance_applied'] > 0)<tr><td>Less: advance adjusted</td><td class="r">- {{ $m($s['advance_applied']) }}</td></tr>@endif
            <tr class="b"><td>{{ $L('Net payable', 'செலுத்த வேண்டியது') }}</td><td class="r">₹ {{ $m($s['net_payable']) }}</td></tr>
            <tr><td>Paid</td><td class="r">{{ $m($s['paid_amount']) }}</td></tr>
            <tr class="b"><td>Balance due</td><td class="r">{{ $m($s['balance_due']) }}</td></tr>
        </table>
    </td>
</tr></table>
<table style="margin-top:20px"><tr>
    <td class="muted">{{ $set['footer'] ?? '' }}</td>
    <td class="r">For {{ $t['name'] ?? '' }}<br><br><br>Authorised Signatory</td>
</tr></table>
</body></html>
