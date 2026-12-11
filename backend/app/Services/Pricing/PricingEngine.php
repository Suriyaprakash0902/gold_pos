<?php

namespace App\Services\Pricing;

use App\Support\Decimal\Dec;
use Illuminate\Validation\ValidationException;

/**
 * The single source of truth for every jewellery calculation.
 * All inputs/outputs are decimal strings. No floats.
 *
 * Rates passed in are ALREADY purity-specific per-gram rates (resolved by RateService),
 * so purity conversion is never applied here a second time.
 */
class PricingEngine
{
    public const VA_TYPES = ['none', 'percent', 'grams', 'fixed'];
    public const MAKING_TYPES = ['none', 'fixed', 'per_gram', 'percent_metal', 'percent_metal_va'];
    public const DISCOUNT_TYPES = ['none', 'fixed', 'percent'];
    public const DISCOUNT_ON = ['total', 'making', 'metal', 'charges'];

    /** Net & fine weight with validation. */
    public function weights(mixed $gross, mixed $stone = '0', mixed $other = '0', mixed $fineness = '1000', string $field = 'gross_weight'): array
    {
        $gross = Dec::of($gross);
        $stone = Dec::of($stone);
        $other = Dec::of($other);
        if (Dec::isNeg($gross) || Dec::isNeg($stone) || Dec::isNeg($other)) {
            throw ValidationException::withMessages([$field => 'Weights cannot be negative.']);
        }
        $net = Dec::sub($gross, Dec::add($stone, $other));
        if (Dec::isNeg($net)) {
            throw ValidationException::withMessages([$field => 'Stone and other weights cannot exceed gross weight.']);
        }
        $fineness = Dec::of($fineness);
        if (Dec::lte($fineness, '0') || Dec::gt($fineness, '1000')) {
            throw ValidationException::withMessages(['fineness' => 'Fineness must be between 0 and 1000.']);
        }

        return [
            'gross_weight' => Dec::weight($gross),
            'stone_weight' => Dec::weight($stone),
            'other_weight' => Dec::weight($other),
            'net_weight' => Dec::weight($net),
            'fine_weight' => Dec::weight(Dec::div(Dec::mul($net, $fineness), '1000')),
        ];
    }

    /**
     * Calculate one sale line.
     *
     * @param  array  $in  rate, gross_weight, stone_weight, other_weight, fineness, va_type, va_value,
     *                     making_type, making_value, stone_charge, hallmark_charge, other_charge,
     *                     discount_type, discount_value, discount_on, tax_rate, intra_state(bool), tax_inclusive(bool)
     */
    public function line(array $in): array
    {
        $w = $this->weights($in['gross_weight'] ?? '0', $in['stone_weight'] ?? '0', $in['other_weight'] ?? '0', $in['fineness'] ?? '1000');
        $net = $w['net_weight'];
        $rate = Dec::of($in['rate'] ?? '0');
        if (Dec::isNeg($rate)) {
            throw ValidationException::withMessages(['rate' => 'Rate cannot be negative.']);
        }

        $metalValue = Dec::mul($net, $rate);

        // ---- Value addition (one charge – percent & grams are two views of the same thing) ----
        $vaType = $in['va_type'] ?? 'none';
        $vaValue = Dec::of($in['va_value'] ?? '0');
        $this->assertNonNeg($vaValue, 'va_value');
        $vaWeight = '0';
        $vaAmount = '0';
        $vaPercent = '0';
        switch ($vaType) {
            case 'percent':
                $vaPercent = $vaValue;
                $vaWeight = Dec::percent($net, $vaValue);
                $vaAmount = Dec::mul(Dec::weight($vaWeight), $rate);
                break;
            case 'grams':
                $vaWeight = $vaValue;
                $vaPercent = Dec::isZero($net) ? '0' : Dec::mul(Dec::div($vaValue, $net), '100');
                $vaAmount = Dec::mul($vaWeight, $rate);
                break;
            case 'fixed':
                $vaAmount = $vaValue;
                break;
            case 'none':
                break;
            default:
                throw ValidationException::withMessages(['va_type' => 'Invalid VA type.']);
        }
        $vaAmount = Dec::money($vaAmount);
        $metalValue = Dec::money($metalValue);

        // ---- Making charge ----
        $mkType = $in['making_type'] ?? 'none';
        $mkValue = Dec::of($in['making_value'] ?? '0');
        $this->assertNonNeg($mkValue, 'making_value');
        $making = match ($mkType) {
            'none' => '0',
            'fixed' => Dec::mul($mkValue, $in['quantity'] ?? '1'),
            'per_gram' => Dec::mul($net, $mkValue),
            'percent_metal' => Dec::percent($metalValue, $mkValue),
            'percent_metal_va' => Dec::percent(Dec::add($metalValue, $vaAmount), $mkValue),
            default => throw ValidationException::withMessages(['making_type' => 'Invalid making charge type.']),
        };
        $making = Dec::money($making);

        $stone = Dec::money($in['stone_charge'] ?? '0');
        $hallmark = Dec::money($in['hallmark_charge'] ?? '0');
        $other = Dec::money($in['other_charge'] ?? '0');
        foreach (['stone_charge' => $stone, 'hallmark_charge' => $hallmark, 'other_charge' => $other] as $k => $v) {
            $this->assertNonNeg($v, $k);
        }

        $gross = Dec::add($metalValue, $vaAmount, $making, $stone, $hallmark, $other);

        // ---- Discount ----
        $dType = $in['discount_type'] ?? 'none';
        $dValue = Dec::of($in['discount_value'] ?? '0');
        $this->assertNonNeg($dValue, 'discount_value');
        $dOn = $in['discount_on'] ?? 'total';
        $base = match ($dOn) {
            'making' => Dec::add($making, $vaAmount),
            'metal' => $metalValue,
            'charges' => Dec::add($vaAmount, $making, $stone, $hallmark, $other),
            default => $gross,
        };
        $discount = match ($dType) {
            'none' => '0',
            'fixed' => $dValue,
            'percent' => Dec::percent($base, $dValue),
            default => throw ValidationException::withMessages(['discount_type' => 'Invalid discount type.']),
        };
        $discount = Dec::money($discount);
        if (Dec::gt($discount, $base)) {
            throw ValidationException::withMessages(['discount_value' => 'Discount cannot exceed the amount it applies to.']);
        }
        $discountPercentOfGross = Dec::isZero($gross) ? '0' : Dec::round(Dec::mul(Dec::div($discount, $gross), '100'), 4);

        $preTax = Dec::sub($gross, $discount);
        $taxRate = Dec::of($in['tax_rate'] ?? '3');
        $tax = $this->tax($preTax, $taxRate, (bool) ($in['intra_state'] ?? true), (bool) ($in['tax_inclusive'] ?? false));

        return array_merge($w, [
            'quantity' => (string) ($in['quantity'] ?? '1'),
            'rate' => Dec::rate($rate),
            'metal_value' => $metalValue,
            'va_type' => $vaType,
            'va_value' => Dec::of($vaValue),
            'va_percent' => Dec::round($vaPercent, 4),
            'va_weight' => Dec::weight($vaWeight),
            'va_amount' => $vaAmount,
            'making_type' => $mkType,
            'making_value' => Dec::of($mkValue),
            'making_amount' => $making,
            'stone_charge' => $stone,
            'hallmark_charge' => $hallmark,
            'other_charge' => $other,
            'gross_amount' => Dec::money($gross),
            'discount_type' => $dType,
            'discount_value' => Dec::of($dValue),
            'discount_on' => $dOn,
            'discount_amount' => $discount,
            'discount_percent' => $discountPercentOfGross,
        ], $tax);
    }

    /** GST for an amount. Inclusive: $amount already contains tax. */
    public function tax(mixed $amount, mixed $rate, bool $intraState, bool $inclusive = false): array
    {
        $amount = Dec::of($amount);
        $rate = Dec::of($rate);
        $taxable = $inclusive
            ? Dec::money(Dec::div($amount, Dec::add('1', Dec::div($rate, '100'))))
            : Dec::money($amount);

        if ($intraState) {
            $half = Dec::div($rate, '2');
            $cgst = Dec::money(Dec::percent($taxable, $half));
            $sgst = $cgst;
            $igst = '0.00';
        } else {
            $cgst = '0.00';
            $sgst = '0.00';
            $igst = Dec::money(Dec::percent($taxable, $rate));
        }
        $taxTotal = Dec::money(Dec::add($cgst, $sgst, $igst));
        if ($inclusive) {
            // Absorb rounding so that taxable + tax == entered amount.
            $taxable = Dec::money(Dec::sub(Dec::money($amount), $taxTotal));
        }

        return [
            'tax_rate' => Dec::round($rate, 2),
            'taxable_amount' => $taxable,
            'cgst_rate' => $intraState ? Dec::round(Dec::div($rate, '2'), 3) : '0.000',
            'sgst_rate' => $intraState ? Dec::round(Dec::div($rate, '2'), 3) : '0.000',
            'igst_rate' => $intraState ? '0.000' : Dec::round($rate, 3),
            'cgst_amount' => $cgst,
            'sgst_amount' => $sgst,
            'igst_amount' => $igst,
            'tax_amount' => $taxTotal,
            'line_total' => Dec::money(Dec::add($taxable, $taxTotal)),
        ];
    }

    /**
     * Invoice totals + settlement.
     *
     * @param  array  $lines  output of line()
     * @param  array  $opts  rounding_step, exchange_credit, chit_applied, advance_applied
     */
    public function invoice(array $lines, array $opts = []): array
    {
        $sum = fn (string $k) => array_reduce($lines, fn ($c, $l) => Dec::add($c, $l[$k] ?? '0'), '0');

        $total = Dec::money($sum('line_total'));
        $step = $opts['rounding_step'] ?? '1';
        $rounded = Dec::isZero($step) ? $total : Dec::roundTo($total, $step);
        $roundOff = Dec::money(Dec::sub($rounded, $total));

        $exchange = Dec::money($opts['exchange_credit'] ?? '0');
        $advance = Dec::money($opts['advance_applied'] ?? '0');
        $this->assertNonNeg($exchange, 'exchange_credit');
        $this->assertNonNeg($advance, 'advance_applied');
        $chit = Dec::money($opts['chit_applied'] ?? '0');
        $this->assertNonNeg($chit, 'chit_applied');
        $net = Dec::money(Dec::sub(Dec::sub(Dec::sub($rounded, $exchange), $chit), $advance));

        return [
            'item_count' => count($lines),
            'total_gross_weight' => Dec::weight($sum('gross_weight')),
            'total_net_weight' => Dec::weight($sum('net_weight')),
            'total_fine_weight' => Dec::weight($sum('fine_weight')),
            'metal_value' => Dec::money($sum('metal_value')),
            'va_amount' => Dec::money($sum('va_amount')),
            'making_amount' => Dec::money($sum('making_amount')),
            'stone_charge' => Dec::money($sum('stone_charge')),
            'other_charges' => Dec::money(Dec::add($sum('hallmark_charge'), $sum('other_charge'))),
            'gross_amount' => Dec::money($sum('gross_amount')),
            'discount_amount' => Dec::money($sum('discount_amount')),
            'taxable_amount' => Dec::money($sum('taxable_amount')),
            'cgst_amount' => Dec::money($sum('cgst_amount')),
            'sgst_amount' => Dec::money($sum('sgst_amount')),
            'igst_amount' => Dec::money($sum('igst_amount')),
            'tax_amount' => Dec::money($sum('tax_amount')),
            'invoice_total_before_round' => $total,
            'round_off' => $roundOff,
            'invoice_total' => $rounded,
            'exchange_credit' => $exchange,
            'advance_applied' => $advance,
            'chit_applied' => $chit,
            // Positive: customer pays. Negative: business owes customer (excess exchange credit).
            'net_payable' => $net,
            'excess_credit' => Dec::isNeg($net) ? Dec::money(Dec::abs($net)) : '0.00',
        ];
    }

    /**
     * Old metal exchange / purchase-from-customer valuation.
     *
     * @param  array  $in  gross_weight, stone_weight, other_weight, deduction_type(percent|grams|none), deduction_value,
     *                     tested_fineness, rate_basis(fine|purity), rate, testing_charge, melting_charge, other_deduction
     */
    public function exchange(array $in): array
    {
        $w = $this->weights($in['gross_weight'] ?? '0', $in['stone_weight'] ?? '0', $in['other_weight'] ?? '0', $in['tested_fineness'] ?? '1000');
        $net = $w['net_weight'];
        $dedType = $in['deduction_type'] ?? 'none';
        $dedValue = Dec::of($in['deduction_value'] ?? '0');
        $this->assertNonNeg($dedValue, 'deduction_value');
        $dedWeight = match ($dedType) {
            'percent' => Dec::percent($net, $dedValue),
            'grams' => $dedValue,
            'none' => '0',
            default => throw ValidationException::withMessages(['deduction_type' => 'Invalid deduction type.']),
        };
        $dedWeight = Dec::weight($dedWeight);
        if (Dec::gt($dedWeight, $net)) {
            throw ValidationException::withMessages(['deduction_value' => 'Deduction cannot exceed net weight.']);
        }
        $recoverable = Dec::weight(Dec::sub($net, $dedWeight));
        $fineness = Dec::of($in['tested_fineness'] ?? '1000');
        $fine = Dec::weight(Dec::div(Dec::mul($recoverable, $fineness), '1000'));

        $basis = $in['rate_basis'] ?? 'fine';
        $rate = Dec::of($in['rate'] ?? '0');
        $this->assertNonNeg($rate, 'rate');
        // Exactly one conversion: fine-rate × fine weight, OR purity-rate × recoverable weight.
        $value = match ($basis) {
            'fine' => Dec::mul($fine, $rate),
            'purity' => Dec::mul($recoverable, $rate),
            default => throw ValidationException::withMessages(['rate_basis' => 'Invalid rate basis.']),
        };
        $value = Dec::money($value);
        $testing = Dec::money($in['testing_charge'] ?? '0');
        $melting = Dec::money($in['melting_charge'] ?? '0');
        $otherDed = Dec::money($in['other_deduction'] ?? '0');
        $charges = Dec::money(Dec::add($testing, $melting, $otherDed));
        $credit = Dec::money(Dec::sub($value, $charges));
        if (Dec::isNeg($credit)) {
            throw ValidationException::withMessages(['other_deduction' => 'Charges exceed the exchange value.']);
        }

        return array_merge($w, [
            'deduction_type' => $dedType,
            'deduction_value' => Dec::of($dedValue),
            'deduction_weight' => $dedWeight,
            'recoverable_weight' => $recoverable,
            'tested_fineness' => Dec::round($fineness, 3),
            'fine_weight' => $fine,
            'rate_basis' => $basis,
            'rate' => Dec::rate($rate),
            'exchange_value' => $value,
            'testing_charge' => $testing,
            'melting_charge' => $melting,
            'other_deduction' => $otherDed,
            'total_charges' => $charges,
            'credit_amount' => $credit,
        ]);
    }

    /**
     * Purchase line cost.
     *
     * @param  array  $in  gross/stone/other weights, fineness, rate_basis(fine|purity), rate, va_weight (wastage grams),
     *                     making_amount, stone_charge, tax_rate, intra_state, quantity
     */
    public function purchaseLine(array $in): array
    {
        $w = $this->weights($in['gross_weight'] ?? '0', $in['stone_weight'] ?? '0', $in['other_weight'] ?? '0', $in['fineness'] ?? '1000');
        $rate = Dec::of($in['rate'] ?? '0');
        $this->assertNonNeg($rate, 'rate');
        $basis = $in['rate_basis'] ?? 'purity';
        $metal = $basis === 'fine' ? Dec::mul($w['fine_weight'], $rate) : Dec::mul($w['net_weight'], $rate);
        $vaWeight = Dec::weight($in['va_weight'] ?? '0');
        $this->assertNonNeg($vaWeight, 'va_weight');
        $vaFineFactor = $basis === 'fine' ? Dec::div(Dec::of($in['fineness'] ?? '1000'), '1000') : '1';
        $vaAmount = Dec::money(Dec::mul(Dec::mul($vaWeight, $vaFineFactor), $rate));
        $making = Dec::money($in['making_amount'] ?? '0');
        $stone = Dec::money($in['stone_charge'] ?? '0');
        $pre = Dec::add(Dec::money($metal), $vaAmount, $making, $stone);
        $tax = $this->tax($pre, $in['tax_rate'] ?? '3', (bool) ($in['intra_state'] ?? true));

        return array_merge($w, [
            'quantity' => (string) ($in['quantity'] ?? '1'),
            'rate_basis' => $basis,
            'rate' => Dec::rate($rate),
            'metal_value' => Dec::money($metal),
            'va_weight' => $vaWeight,
            'va_amount' => $vaAmount,
            'making_amount' => $making,
            'stone_charge' => $stone,
            // Inventory cost excludes recoverable input GST.
            'cost_amount' => $tax['taxable_amount'],
        ], $tax);
    }

    private function assertNonNeg(string $v, string $field): void
    {
        if (Dec::isNeg($v)) {
            throw ValidationException::withMessages([$field => 'Value cannot be negative.']);
        }
    }
}
