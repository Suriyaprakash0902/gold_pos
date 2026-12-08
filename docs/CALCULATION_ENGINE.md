# Calculation engine

Single implementation: `backend/app/Services/Pricing/PricingEngine.php`. POS, Quick Sale, previews, purchases,
exchanges and returns all use it. The React screens never calculate final amounts – they call `POST /sales/preview`
(debounced) and display the server's numbers.

## Arithmetic
* bcmath decimal strings everywhere (`App\Support\Decimal\Dec`), 10-dp intermediate precision, **half-away-from-zero** rounding.
* Storage: weights `NUMERIC(18,3)`, rates `NUMERIC(20,6)`, money `NUMERIC(20,2)`, fineness `NUMERIC(7,3)`.
* Money is rounded per component (metal, VA, making, …) before summing, so printed lines always add up.

## Weights
```
Net = Gross − Stone − Other non-metal          (negative / stone > gross → rejected)
Fine = Net × Fineness / 1000
```

## Rates
* Stored per gram; entry accepted per gram, per 10 g or per kg.
* Resolution order: location-specific purity rate → business-wide purity rate → **derived** from the metal's
  reference purity: `Reference rate × Target fineness / Reference fineness`.
  Derivation only happens when no purity-specific rate exists, so conversion is never applied twice.
* Billing is blocked when no rate exists, or (setting `require_daily_rate`) when it was not entered today.
* Every sale line stores the `metal_rate_id`, the system rate and the applied rate; rate rows are immutable
  (DB trigger), so later rate changes can never alter past invoices.

## Sale line
```
Metal value  = Net × Rate
VA           percent: VA g = Net × % / 100 ; VA ₹ = VA g × Rate
             grams:   VA ₹ = VA g × Rate        (VA % shown = VA g / Net – same single charge)
             fixed:   VA ₹ = entered amount
Making       fixed (× qty) | ₹/g × Net | % of metal | % of (metal + VA) | none
Gross amount = Metal + VA + Making + Stone + Hallmark + Other
Discount     fixed | percent, on total | making+VA | metal | charges   (cannot exceed its base)
Taxable      = Gross amount − Discount
GST          intra-state: CGST = SGST = Taxable × rate/2 ; inter-state: IGST = Taxable × rate
             tax-inclusive mode: Taxable = Amount / (1 + rate), remainder absorbed so Taxable + Tax = Amount
Line total   = Taxable + GST
```
Tax rate comes from the product's tax rate or the tenant default (3 %, HSN 7113). Place of supply = customer state
(state code or GSTIN prefix) vs location state.

## Invoice & settlement
```
Invoice total  = round_to(step, Σ line totals)      round-off stored separately (default step ₹1)
Net payable    = Invoice total − Exchange credit − Advance applied
```
Exchange credit is a **purchase from the customer** (journal: Dr Old Metal Stock / Cr Receivable). It never reduces
taxable value and never appears as a discount. If it exceeds the bill, the excess must be paid out in cash
(`exchange.payout`) or kept as customer advance – it is never discarded.

## Approval limits
* Discount % = total discount / total gross amount. Above the role limit (or without `sales.discount`) → approval token.
* Rate change % = |applied − system| / system. Above limit (or without `sales.override_rate`) → approval token.
* Tokens are single-use, belong to the requester, expire after 4 h and must cover the requested %.

## Old metal exchange
```
Net            = Gross − Stone − Other
Recoverable    = Net − melting deduction (percent or grams)
Fine           = Recoverable × Tested fineness / 1000
Value (fine basis)    = Fine × Fine-metal buying rate      (fine rate = reference buy rate × 1000 / reference fineness)
Value (purity basis)  = Recoverable × Purity buying rate    (no second conversion)
Credit         = Value − testing − melting − other deductions   (must be ≥ 0)
```

## Purchases & costing
`Cost = metal + wastage + making + stone (taxable, input GST excluded) + share of freight/hallmarking` (allocated by
taxable value). Tagged items keep their specific cost; bulk pools use **weighted average per net gram**
(last unit takes the residue). COGS is stored on each sale line at the moment of sale, so profit reports use
historical cost, never today's rate.

## Returns
Pro-rated from the original line by returned net weight (tags: full only). The final return of a line takes the
rounding remainder, so returns reconcile exactly with the invoice.
