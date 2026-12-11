<?php

namespace Tests\Feature;

use App\Models\ChitEnrollment;
use App\Models\JournalEntryLine;
use App\Models\Payment;
use App\Models\Purity;
use App\Models\Sale;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ChitSchemeTest extends TestCase
{
    private array $w;

    protected function setUp(): void
    {
        parent::setUp();
        $this->w = $this->world();
        $this->openRegister($this->w, $this->w['admin'], $this->w['main']->id);
    }

    private function api(?string $idem = null)
    {
        return $this->as($this->w['admin'], $this->w['main']->id, $idem ?? uniqid('k', true));
    }

    private function scheme(array $over = []): int
    {
        return $this->api()->postJson('/api/v1/chit-schemes', array_merge([
            'code' => 'S'.random_int(100, 999), 'name' => 'Swarna 11+1', 'scheme_type' => 'amount', 'installment_amount' => '1000',
            'duration_months' => 11, 'bonus_type' => 'installments', 'bonus_value' => '1', 'is_active' => true,
        ], $over))->assertCreated()->json('data.id');
    }

    private function enroll(int $schemeId, ?string $firstPayment = '1000'): int
    {
        return $this->api()->postJson('/api/v1/chits', array_filter([
            'chit_scheme_id' => $schemeId, 'customer_id' => $this->w['customer']->id,
            'payments' => $firstPayment ? [['method' => 'cash', 'amount' => $firstPayment]] : null,
        ]))->assertCreated()->json('data.id');
    }

    private function collect(int $id, int $months, string $amount)
    {
        return $this->api()->postJson("/api/v1/chits/{$id}/collect", ['months' => $months, 'payments' => [['method' => 'cash', 'amount' => $amount]]]);
    }

    private function cart(array $extra = [], string $grams = '5.000'): array
    {
        return array_merge(['customer_id' => $this->w['customer']->id, 'items' => [['product_id' => $this->w['bulk']->id, 'gross_weight' => $grams]]], $extra);
    }

    private function assertBooksBalance(): void
    {
        $t = JournalEntryLine::selectRaw('COALESCE(SUM(debit),0) d, COALESCE(SUM(credit),0) c')->first();
        $this->assertSame((string) $t->d, (string) $t->c);
    }

    private function accountBalance(string $code): string
    {
        return (string) DB::table('journal_entry_lines as l')->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('a.tenant_id', $this->w['tenant']->id)->where('a.code', $code)
            ->selectRaw('COALESCE(SUM(l.credit - l.debit), 0) AS b')->value('b');
    }

    public function test_amount_scheme_full_lifecycle_with_pos_redemption_and_cancellation(): void
    {
        $id = $this->enroll($this->scheme());
        $e = ChitEnrollment::find($id);
        $this->assertSame('active', $e->status);
        $this->assertSame(1, $e->installments_paid);
        $this->assertSame('1000.00', $e->total_paid);
        $this->assertSame('1000.00', $this->accountBalance('2150'));

        // Not redeemable before maturity.
        $msg = $this->api()->postJson('/api/v1/sales/preview', $this->cart(['chit_ids' => [$id]]))->assertStatus(422)->json('message');
        $this->assertStringContainsString('10 instalment(s) still due before it can be redeemed.', $msg);

        // Wrong amount is refused; then pay the remaining 10 months at once.
        $this->collect($id, 2, '1000')->assertStatus(422);
        $this->collect($id, 10, '10000')->assertCreated();
        $e->refresh();
        $this->assertSame('matured', $e->status);
        $this->assertSame('11000.00', $e->total_paid);
        $this->collect($id, 1, '1000')->assertStatus(422); // nothing left to collect

        // 11 paid + 1 instalment bonus = 12,000 against the bill.
        $p = $this->api()->postJson('/api/v1/sales/preview', $this->cart(['chit_ids' => [$id]]))->assertOk()->json('data');
        $this->assertSame('12000.00', $p['totals']['chit_applied']);
        $this->assertSame('12000.00', $p['chits'][0]['value']);
        $this->assertSame('1000.00', $p['chits'][0]['bonus']);
        $net = $p['totals']['net_payable'];
        $this->assertSame(bcsub($p['totals']['invoice_total'], '12000', 2), $net);

        $sale = $this->api()->postJson('/api/v1/sales', $this->cart(['chit_ids' => [$id], 'payments' => [['method' => 'cash', 'amount' => $net]]]))->assertCreated()->json('data');
        $this->assertSame('12000.00', $sale['chit_applied']);
        $this->assertSame('0.00', $sale['balance_due']);
        $e->refresh();
        $this->assertSame('redeemed', $e->status);
        $this->assertSame($sale['id'], $e->redeemed_sale_id);
        $this->assertSame('0.00', $this->accountBalance('2150')); // deposits released
        $this->assertSame('-1000.00', $this->accountBalance('6200')); // bonus expense
        $this->assertSame('0.00', $this->w['customer']->fresh()->balance);
        $this->assertBooksBalance();

        // A redeemed chit cannot be used twice.
        $this->api()->postJson('/api/v1/sales/preview', $this->cart(['chit_ids' => [$id]]))->assertStatus(422);

        // Cancelling the invoice gives the membership back.
        $this->api()->postJson("/api/v1/sales/{$sale['id']}/cancel", ['reason' => 'Customer changed mind'])->assertOk();
        $e->refresh();
        $this->assertSame('matured', $e->status);
        $this->assertNull($e->redeemed_sale_id);
        $this->assertSame('11000.00', $this->accountBalance('2150'));
        $this->assertSame('0.00', $this->accountBalance('6200'));
        $this->assertSame('0.00', $this->w['customer']->fresh()->balance);
        $this->assertBooksBalance();
    }

    public function test_chit_value_above_the_bill_goes_to_customer_advance(): void
    {
        $id = $this->enroll($this->scheme(['installment_amount' => '5000', 'duration_months' => 3, 'bonus_type' => 'fixed', 'bonus_value' => '500']), '5000');
        $this->collect($id, 2, '10000')->assertCreated();

        // ~1 g bill is far below the 15,500 chit value.
        $p = $this->api()->postJson('/api/v1/sales/preview', $this->cart(['chit_ids' => [$id]], '1.000'))->assertOk()->json('data');
        $total = $p['totals']['invoice_total'];
        $this->assertSame($total, $p['totals']['chit_applied']);
        $this->assertSame('0.00', $p['totals']['net_payable']);
        $toAdvance = bcsub('15500', $total, 2);
        $this->assertSame($toAdvance, $p['totals']['chit_to_advance']);

        $this->api()->postJson('/api/v1/sales', $this->cart(['chit_ids' => [$id]], '1.000'))->assertCreated();
        $this->assertSame($toAdvance, $this->w['customer']->fresh()->advance_balance);
        $this->assertSame($toAdvance, ChitEnrollment::find($id)->redeemed_to_advance);
        $this->assertBooksBalance();
    }

    public function test_weight_scheme_accumulates_gold_and_redeems_at_todays_rate(): void
    {
        $p22 = Purity::where('metal_id', $this->w['gold']->id)->where('label', '22K')->first();
        $id = $this->enroll($this->scheme(['scheme_type' => 'weight', 'purity_id' => $p22->id, 'installment_amount' => '7200', 'duration_months' => 2,
            'bonus_type' => 'percent', 'bonus_value' => '10']), '7200');
        $this->collect($id, 1, '7200')->assertCreated();
        $e = ChitEnrollment::find($id);
        $this->assertSame('2.000', $e->total_weight); // 7200 / 7200 per gram, twice
        $this->assertSame('1.000', $e->installments()->first()->weight);
        $this->assertSame('7200.000000', $e->installments()->first()->rate_per_gram);

        $show = $this->api()->getJson("/api/v1/chits/{$id}")->assertOk()->json('data.valuation');
        $this->assertTrue($show['eligible']);
        $this->assertSame('0.200', $show['bonus_weight']); // 10 % bonus grams
        $this->assertSame('15840.00', $show['value']); // 2.2 g × 7200
        $this->assertSame('1440.00', $show['bonus']);
    }

    public function test_early_closure_refunds_minus_charge(): void
    {
        $id = $this->enroll($this->scheme(), '1000');
        $this->collect($id, 1, '1000')->assertCreated();
        $this->api()->postJson("/api/v1/chits/{$id}/close", ['reason' => 'Customer moving away', 'closure_charge' => '100', 'method' => 'cash'])->assertOk();
        $e = ChitEnrollment::find($id);
        $this->assertSame('closed', $e->status);
        $this->assertSame('1900.00', $e->refund_amount);
        $this->assertSame(1, Payment::where('reference_type', 'chit_enrollment')->where('reference_id', $id)->where('direction', 'out')->count());
        $this->assertSame('0.00', $this->accountBalance('2150'));
        $this->assertSame('100.00', $this->accountBalance('4920'));
        $this->assertBooksBalance();
        $this->collect($id, 1, '1000')->assertStatus(422);
    }

    public function test_permissions_and_customer_ownership(): void
    {
        $id = $this->enroll($this->scheme(['duration_months' => 1]), '1000'); // matured immediately
        $sales = $this->staff($this->w, 'Sales Executive', [$this->w['main']->id]);
        $this->as($sales, $this->w['main']->id, 'x1')->postJson("/api/v1/chits/{$id}/close", ['reason' => 'no permission'])->assertForbidden();
        $this->as($sales, $this->w['main']->id, 'x2')->postJson('/api/v1/chit-schemes', ['code' => 'NOPE'])->assertForbidden();

        // Another customer cannot redeem this chit.
        $other = \App\Models\Customer::create(['name' => 'Other', 'mobile' => '9000000001', 'state_code' => '33']);
        $this->api()->postJson('/api/v1/sales/preview', ['customer_id' => $other->id, 'items' => [['product_id' => $this->w['bulk']->id, 'gross_weight' => '1']], 'chit_ids' => [$id]])
            ->assertStatus(422)->assertJsonFragment(['chit_ids' => ['Chit '.ChitEnrollment::find($id)->enrollment_number.' belongs to another customer.']]);
    }
}
