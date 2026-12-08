<?php

namespace Tests\Unit;

use App\Services\Pricing\PricingEngine;
use App\Support\Decimal\Dec;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PricingEngineTest extends TestCase
{
    private PricingEngine $e;

    protected function setUp(): void
    {
        parent::setUp();
        $this->e = new PricingEngine();
    }

    private function base(array $o = []): array
    {
        return array_merge(['rate' => '7200', 'gross_weight' => '10.000', 'stone_weight' => '0', 'fineness' => '916', 'va_type' => 'none',
            'making_type' => 'none', 'discount_type' => 'none', 'tax_rate' => '3', 'intra_state' => true], $o);
    }

    public function test_decimal_rounding_is_half_up_and_float_free(): void
    {
        $this->assertSame('0.30', Dec::money(Dec::add('0.1', '0.2')));
        $this->assertSame('2.68', Dec::money('2.675'));
        $this->assertSame('-2.68', Dec::money('-2.675'));
        $this->assertSame('10.000', Dec::weight('9.9995'));
        $this->assertSame('1235.00', Dec::roundTo('1234.50', '1'));
        $this->assertSame('1234.50', Dec::roundTo('1234.46', '0.10'));
    }

    public function test_net_and_fine_weight(): void
    {
        $w = $this->e->weights('12.500', '0.350', '0.150', '916');
        $this->assertSame('12.000', $w['net_weight']);
        $this->assertSame('10.992', $w['fine_weight']);
    }

    public function test_stone_heavier_than_gross_is_rejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->e->weights('5', '6');
    }

    public function test_negative_weight_is_rejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->e->weights('-1');
    }

    public function test_metal_value_uses_net_weight(): void
    {
        $l = $this->e->line($this->base(['gross_weight' => '10.500', 'stone_weight' => '0.500']));
        $this->assertSame('72000.00', $l['metal_value']);
    }

    public function test_va_percentage(): void
    {
        $l = $this->e->line($this->base(['va_type' => 'percent', 'va_value' => '12']));
        // 10 g ?? 12 % = 1.2 g ?? 7200
        $this->assertSame('1.200', $l['va_weight']);
        $this->assertSame('8640.00', $l['va_amount']);
    }

    public function test_va_grams_and_equivalent_percent_are_one_charge(): void
    {
        $l = $this->e->line($this->base(['va_type' => 'grams', 'va_value' => '1.2']));
        $this->assertSame('8640.00', $l['va_amount']);
        $this->assertSame('12.0000', $l['va_percent']); // synchronised view, not a second charge
        $this->assertSame(Dec::money(Dec::add($l['metal_value'], $l['va_amount'])), $l['gross_amount']);
    }

    public function test_fixed_va(): void
    {
        $l = $this->e->line($this->base(['va_type' => 'fixed', 'va_value' => '2500']));
        $this->assertSame('2500.00', $l['va_amount']);
        $this->assertSame('0.000', $l['va_weight']);
    }

    public function test_making_charge_modes(): void
    {
        $this->assertSame('3500.00', $this->e->line($this->base(['making_type' => 'per_gram', 'making_value' => '350']))['making_amount']);
        $this->assertSame('1000.00', $this->e->line($this->base(['making_type' => 'fixed', 'making_value' => '500', 'quantity' => '2']))['making_amount']);
        $this->assertSame('7200.00', $this->e->line($this->base(['making_type' => 'percent_metal', 'making_value' => '10']))['making_amount']);
        // 10 % of (72000 + 8640)
        $this->assertSame('8064.00', $this->e->line($this->base(['va_type' => 'percent', 'va_value' => '12', 'making_type' => 'percent_metal_va', 'making_value' => '10']))['making_amount']);
    }

    public function test_gst_intra_state_split(): void
    {
        $l = $this->e->line($this->base(['making_type' => 'per_gram', 'making_value' => '350', 'stone_charge' => '1200']));
        // 72000 + 3500 + 1200 = 76700 taxable
        $this->assertSame('76700.00', $l['taxable_amount']);
        $this->assertSame('1150.50', $l['cgst_amount']);
        $this->assertSame('1150.50', $l['sgst_amount']);
        $this->assertSame('0.00', $l['igst_amount']);
        $this->assertSame('79001.00', $l['line_total']);
    }

    public function test_gst_inter_state_igst(): void
    {
        $l = $this->e->line($this->base(['intra_state' => false]));
        $this->assertSame('2160.00', $l['igst_amount']);
        $this->assertSame('0.00', $l['cgst_amount']);
    }

    public function test_tax_inclusive_reconciles_exactly(): void
    {
        $t = $this->e->tax('10300', '3', true, true);
        $this->assertSame('10000.00', $t['taxable_amount']);
        $this->assertSame('10300.00', $t['line_total']);
    }

    public function test_discount_on_making_only(): void
    {
        $l = $this->e->line($this->base(['making_type' => 'per_gram', 'making_value' => '350', 'discount_type' => 'percent', 'discount_value' => '50', 'discount_on' => 'making']));
        $this->assertSame('1750.00', $l['discount_amount']);
        $this->assertSame('73750.00', $l['taxable_amount']);
    }

    public function test_discount_cannot_exceed_base(): void
    {
        $this->expectException(ValidationException::class);
        $this->e->line($this->base(['making_type' => 'per_gram', 'making_value' => '100', 'discount_type' => 'fixed', 'discount_value' => '5000', 'discount_on' => 'making']));
    }

    public function test_invoice_settlement_exchange_is_not_a_discount(): void
    {
        $l = $this->e->line($this->base());
        $inv = $this->e->invoice([$l], ['exchange_credit' => '30000', 'advance_applied' => '5000']);
        $this->assertSame('72000.00', $inv['taxable_amount']); // taxable NOT reduced by exchange
        $this->assertSame('74160.00', $inv['invoice_total']);
        $this->assertSame('39160.00', $inv['net_payable']);
    }

    public function test_excess_exchange_credit_is_reported_not_discarded(): void
    {
        $inv = $this->e->invoice([$this->e->line($this->base(['gross_weight' => '1']))], ['exchange_credit' => '10000']);
        $this->assertSame('7416.00', $inv['invoice_total']);
        $this->assertSame('2584.00', $inv['excess_credit']);
    }

    public function test_rounding_and_round_off(): void
    {
        $inv = $this->e->invoice([$this->e->line($this->base(['gross_weight' => '1.234']))], ['rounding_step' => '1']);
        // 1.234 ?? 7200 = 8884.80 + 3 % = 9151.34 ??? 9151
        $this->assertSame('9151.34', $inv['invoice_total_before_round']);
        $this->assertSame('9151.00', $inv['invoice_total']);
        $this->assertSame('-0.34', $inv['round_off']);
    }

    public function test_exchange_fine_basis(): void
    {
        $x = $this->e->exchange(['gross_weight' => '10', 'stone_weight' => '0.5', 'deduction_type' => 'percent', 'deduction_value' => '2',
            'tested_fineness' => '875', 'rate_basis' => 'fine', 'rate' => '7657.66', 'testing_charge' => '100']);
        // net 9.5, deduction 0.19 ??? 9.310 recoverable ?? 0.875 = 8.146 fine
        $this->assertSame('9.310', $x['recoverable_weight']);
        $this->assertSame('8.146', $x['fine_weight']);
        $this->assertSame(Dec::money(Dec::mul('8.146', '7657.66')), $x['exchange_value']);
        $this->assertSame(Dec::money(Dec::sub($x['exchange_value'], '100')), $x['credit_amount']);
    }

    public function test_exchange_purity_basis_never_converts_twice(): void
    {
        $x = $this->e->exchange(['gross_weight' => '10', 'tested_fineness' => '916', 'rate_basis' => 'purity', 'rate' => '7000']);
        // purity-specific rate ?? recoverable weight ??? fineness NOT applied again
        $this->assertSame('70000.00', $x['exchange_value']);
        $this->assertSame('9.160', $x['fine_weight']); // informational only
    }

    public function test_exchange_charges_cannot_exceed_value(): void
    {
        $this->expectException(ValidationException::class);
        $this->e->exchange(['gross_weight' => '0.1', 'tested_fineness' => '500', 'rate_basis' => 'fine', 'rate' => '100', 'melting_charge' => '1000']);
    }

    public function test_purchase_line_cost_excludes_input_gst(): void
    {
        $p = $this->e->purchaseLine(['gross_weight' => '10', 'fineness' => '916', 'rate_basis' => 'purity', 'rate' => '6950', 'va_weight' => '0.2', 'making_amount' => '500', 'tax_rate' => '3']);
        $this->assertSame('69500.00', $p['metal_value']);
        $this->assertSame('1390.00', $p['va_amount']);
        $this->assertSame('71390.00', $p['cost_amount']);
        $this->assertSame('2141.70', $p['tax_amount']);
    }
}
