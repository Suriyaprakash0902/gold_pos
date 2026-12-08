<?php

namespace Tests\Feature;

use App\Models\ApprovalRequest;
use App\Models\InventoryBalance;
use App\Models\Payment;
use App\Models\ProductTag;
use App\Models\Purity;
use App\Models\Sale;
use App\Models\StockPool;
use App\Services\Rates\RateService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SalesFlowTest extends TestCase
{
    private array $w;

    protected function setUp(): void
    {
        parent::setUp();
        $this->w = $this->world();
        $this->openRegister($this->w, $this->w['admin'], $this->w['main']->id);
    }

    private function cart(array $items, array $extra = []): array
    {
        return array_merge(['customer_id' => $this->w['customer']->id, 'items' => $items], $extra);
    }

    private function preview(array $cart): array
    {
        return $this->as($this->w['admin'], $this->w['main']->id)->postJson('/api/v1/sales/preview', $cart)->assertOk()->json('data');
    }

    private function checkout(array $cart, ?string $key = null, $user = null)
    {
        $preview = $this->preview($cart);
        $cart['payments'] ??= [['method' => 'cash', 'amount' => $preview['totals']['net_payable']]];

        return $this->as($user ?? $this->w['admin'], $this->w['main']->id, $key ?? uniqid('k', true))->postJson('/api/v1/sales', $cart);
    }

    public function test_tagged_sale_deducts_stock_and_snapshots_rate(): void
    {
        $tag = $this->w['tags'][0];
        $res = $this->checkout($this->cart([['product_tag_id' => $tag->id]]))->assertCreated();
        $sale = Sale::find($res->json('data.id'));
        $this->assertSame('finalized', $sale->status);
        $this->assertSame('sold', $tag->fresh()->status);
        $this->assertSame('7200.000000', $sale->items[0]->rate);
        $this->assertSame($tag->cost_amount, $sale->items[0]->cost_amount); // specific cost for tagged item
        $bal = InventoryBalance::where('product_id', $this->w['tagged']->id)->where('location_id', $this->w['main']->id)->first();
        $this->assertSame('1.000', $bal->quantity);
        $this->assertSame('12.000', $bal->net_weight);
    }

    public function test_tagged_item_cannot_be_sold_twice(): void
    {
        $tag = $this->w['tags'][0];
        $this->checkout($this->cart([['product_tag_id' => $tag->id]]))->assertCreated();
        $this->as($this->w['admin'], $this->w['main']->id, 'second')->postJson('/api/v1/sales', $this->cart([['product_tag_id' => $tag->id]], ['payments' => [['method' => 'cash', 'amount' => '1000']]]))
            ->assertStatus(422);
        $this->assertSame(1, Sale::where('status', 'finalized')->count());
    }

    public function test_duplicate_checkout_with_same_idempotency_key_creates_one_bill(): void
    {
        $cart = $this->cart([['product_id' => $this->w['bulk']->id, 'gross_weight' => '5.000']]);
        $a = $this->checkout($cart, 'same-key-1')->assertCreated();
        $preview = $this->preview($cart);
        $cart['payments'] = [['method' => 'cash', 'amount' => $preview['totals']['net_payable']]];
        $b = $this->as($this->w['admin'], $this->w['main']->id, 'same-key-1')->postJson('/api/v1/sales', $cart)->assertCreated();
        $this->assertSame($a->json('data.id'), $b->json('data.id'));
        $this->assertSame('true', $b->headers->get('Idempotent-Replay'));
        $this->assertSame(1, Sale::where('status', 'finalized')->count());
        $this->assertSame('95.000', StockPool::where('product_id', $this->w['bulk']->id)->first()->net_weight);
    }

    public function test_bulk_sale_uses_weighted_average_cost(): void
    {
        $pool = StockPool::where('product_id', $this->w['bulk']->id)->first();
        $expected = bcmul('5', bcdiv($pool->cost_amount, $pool->net_weight, 10), 2);
        $res = $this->checkout($this->cart([['product_id' => $this->w['bulk']->id, 'gross_weight' => '5.000']]))->assertCreated();
        $this->assertEqualsWithDelta((float) $expected, (float) $res->json('data.items.0.cost_amount'), 0.01);
    }

    public function test_failed_checkout_rolls_back_completely(): void
    {
        $tag = $this->w['tags'][0];
        $before = DB::table('inventory_movements')->count();
        // Underpayment without credit → rejected after stock was locked.
        $this->as($this->w['admin'], $this->w['main']->id, 'fail-1')->postJson('/api/v1/sales', $this->cart([['product_tag_id' => $tag->id]], ['payments' => [['method' => 'cash', 'amount' => '100']]]))
            ->assertStatus(422);
        $this->assertSame('in_stock', $tag->fresh()->status);
        $this->assertSame($before, DB::table('inventory_movements')->count());
        $this->assertSame(0, Sale::count());
        $this->assertSame(0, DB::table('idempotency_keys')->where('key', 'fail-1')->count()); // retry allowed
    }

    public function test_historical_invoice_is_unchanged_after_rate_update(): void
    {
        $res = $this->checkout($this->cart([['product_tag_id' => $this->w['tags'][0]->id]]))->assertCreated();
        $total = $res->json('data.invoice_total');
        $this->inContext($this->w, $this->w['admin'], $this->w['main']->id);
        $p22 = Purity::where('metal_id', $this->w['gold']->id)->where('label', '22K')->first();
        app(RateService::class)->record([['purity_id' => $p22->id, 'rate_type' => 'sell', 'input_unit' => 'gram', 'input_value' => '9999']], null, null, 'spike', $this->w['admin']->id);
        $again = $this->as($this->w['admin'], $this->w['main']->id)->getJson('/api/v1/sales/'.$res->json('data.id'))->assertOk();
        $this->assertSame($total, $again->json('data.invoice_total'));
        $this->assertSame('7200.000000', $again->json('data.items.0.rate'));
    }

    public function test_split_payments_reconcile(): void
    {
        $cart = $this->cart([['product_id' => $this->w['bulk']->id, 'gross_weight' => '2.000']]);
        $net = $this->preview($cart)['totals']['net_payable'];
        $cash = '5000.00';
        $card = bcsub($net, $cash, 2);
        $res = $this->as($this->w['admin'], $this->w['main']->id, 'split')->postJson('/api/v1/sales', $cart + ['payments' => [
            ['method' => 'cash', 'amount' => $cash], ['method' => 'card', 'amount' => $card, 'reference_no' => 'TXN123'],
        ]])->assertCreated();
        $id = $res->json('data.id');
        $this->assertSame(2, Payment::where('reference_type', 'sale')->where('reference_id', $id)->count());
        $this->assertSame($net, Payment::where('reference_type', 'sale')->where('reference_id', $id)->sum('amount') === null ? '0' : bcadd((string) Payment::where('reference_type', 'sale')->where('reference_id', $id)->sum('amount'), '0', 2));
        $this->assertSame('0.00', Sale::find($id)->balance_due);
    }

    public function test_card_payment_requires_reference(): void
    {
        $this->as($this->w['admin'], $this->w['main']->id, 'card-ref')->postJson('/api/v1/sales', $this->cart([['product_id' => $this->w['bulk']->id, 'gross_weight' => '1']], ['payments' => [['method' => 'card', 'amount' => '100']]]))
            ->assertStatus(422)->assertJsonPath('code', 'validation_error');
    }

    public function test_cashier_discount_above_limit_requires_approval_token(): void
    {
        $cashier = $this->staff($this->w, 'Cashier', [$this->w['main']->id]);
        $manager = $this->staff($this->w, 'Branch Manager', [$this->w['main']->id]);
        $reg = new \App\Models\CashRegister();
        $reg->forceFill(['location_id' => $this->w['main']->id, 'name' => 'Counter 2', 'is_active' => true])->save();
        $this->inContext($this->w, $cashier, $this->w['main']->id);
        app(\App\Services\Finance\CashRegisterService::class)->open($reg->id, '5000', null);
        $cart = $this->cart([['product_id' => $this->w['bulk']->id, 'gross_weight' => '2.000', 'discount_type' => 'percent', 'discount_value' => '5']]);
        $net = $this->as($cashier, $this->w['main']->id)->postJson('/api/v1/sales/preview', $cart)->assertOk()->json('data.totals.net_payable');
        $cart['payments'] = [['method' => 'cash', 'amount' => $net]];

        // Cashier limit is 2 % → blocked
        $this->as($cashier, $this->w['main']->id, 'd1')->postJson('/api/v1/sales', $cart)->assertStatus(422)->assertJsonPath('code', 'approval_required');

        // Request → manager approves → cashier checks out with token
        $req = $this->as($cashier, $this->w['main']->id)->postJson('/api/v1/approvals', ['type' => 'discount', 'percent' => '5', 'reason' => 'Regular customer'])->assertCreated();
        $id = $req->json('data.id');
        $this->as($cashier, $this->w['main']->id)->postJson("/api/v1/approvals/{$id}/decide", ['decision' => 'approve'])->assertStatus(403); // no self-approval
        $this->as($manager, $this->w['main']->id)->postJson("/api/v1/approvals/{$id}/decide", ['decision' => 'approve', 'note' => 'ok'])->assertOk();
        $cart['approvals'] = ['discount' => $id];
        $this->as($cashier, $this->w['main']->id, 'd2')->postJson('/api/v1/sales', $cart)->assertCreated();
        // Token is single-use
        $this->as($cashier, $this->w['main']->id, 'd3')->postJson('/api/v1/sales', $cart)->assertStatus(422);
        $this->assertNotNull(ApprovalRequest::find($id)->payload['consumed_at'] ?? null);
    }

    public function test_rejected_request_needs_reason_and_cannot_be_used(): void
    {
        $cashier = $this->staff($this->w, 'Cashier', [$this->w['main']->id]);
        $manager = $this->staff($this->w, 'Branch Manager', [$this->w['main']->id]);
        $id = $this->as($cashier, $this->w['main']->id)->postJson('/api/v1/approvals', ['type' => 'discount', 'percent' => '4', 'reason' => 'x x'])->json('data.id');
        $this->as($manager, $this->w['main']->id)->postJson("/api/v1/approvals/{$id}/decide", ['decision' => 'reject'])->assertStatus(422);
        $this->as($manager, $this->w['main']->id)->postJson("/api/v1/approvals/{$id}/decide", ['decision' => 'reject', 'note' => 'Too high'])->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->as($manager, $this->w['main']->id)->postJson("/api/v1/approvals/{$id}/decide", ['decision' => 'approve', 'note' => 'changed mind'])->assertStatus(422);
    }

    public function test_rate_override_requires_permission(): void
    {
        $sales = $this->staff($this->w, 'Sales Executive', [$this->w['main']->id]);
        $this->as($sales, $this->w['main']->id)->postJson('/api/v1/sales/preview', $this->cart([['product_id' => $this->w['bulk']->id, 'gross_weight' => '1', 'rate' => '7000']]))
            ->assertOk()->assertJsonPath('data.approvals.rate_override_needs_approval', true);
    }

    public function test_quick_sale_deducts_authorised_bulk_pool(): void
    {
        $cart = $this->cart([['product_id' => $this->w['bulk']->id, 'item_name' => 'Custom ring', 'gross_weight' => '3.500', 'stone_weight' => '0.500', 'va_type' => 'percent', 'va_value' => '8']], ['sale_type' => 'quick']);
        $net = $this->preview($cart)['totals']['net_payable'];
        $res = $this->as($this->w['admin'], $this->w['main']->id, 'q1')->postJson('/api/v1/sales/quick', $cart + ['payments' => [['method' => 'upi', 'amount' => $net, 'reference_no' => 'UPI1']]])->assertCreated();
        $this->assertSame('quick', $res->json('data.sale_type'));
        $this->assertSame('Custom ring', $res->json('data.items.0.item_name'));
        $this->assertSame('97.000', StockPool::where('product_id', $this->w['bulk']->id)->first()->net_weight);
    }

    public function test_quick_sale_cannot_oversell(): void
    {
        $this->as($this->w['admin'], $this->w['main']->id, 'q2')->postJson('/api/v1/sales/quick', $this->cart([['product_id' => $this->w['bulk']->id, 'gross_weight' => '150']], ['payments' => [['method' => 'cash', 'amount' => '1']]]))
            ->assertStatus(422);
        $this->assertSame('100.000', StockPool::where('product_id', $this->w['bulk']->id)->first()->net_weight);
    }

    public function test_exchange_credit_applied_and_old_metal_stock_kept_separate(): void
    {
        $cart = $this->cart([['product_tag_id' => $this->w['tags'][0]->id]], ['exchange_items' => [
            ['metal_id' => $this->w['gold']->id, 'gross_weight' => '5', 'tested_fineness' => '916', 'rate_basis' => 'fine', 'description' => 'Old chain'],
        ]]);
        $p = $this->preview($cart);
        $credit = $p['exchange_items'][0]['credit_amount'];
        $this->assertSame($p['totals']['invoice_total'], bcadd($p['totals']['net_payable'], $credit, 2));
        $this->assertSame($p['totals']['taxable_amount'], $p['lines'][0]['taxable_amount']); // exchange does not reduce taxable value
        $res = $this->checkout($cart)->assertCreated();
        $this->assertSame($credit, $res->json('data.exchange_credit'));
        $batch = DB::table('old_metal_batches')->first();
        $this->assertSame('4.580', $batch->fine_weight);
        $this->assertSame(0, DB::table('inventory_balances')->whereNull('product_id')->count());
        $this->assertSame(1, DB::table('inventory_movements')->where('stock_bucket', 'old_metal')->count());
    }

    public function test_excess_exchange_credit_goes_to_customer_advance(): void
    {
        $cart = $this->cart([['product_id' => $this->w['bulk']->id, 'gross_weight' => '1']], ['exchange_items' => [
            ['metal_id' => $this->w['gold']->id, 'gross_weight' => '5', 'tested_fineness' => '916'],
        ]]);
        $this->as($this->w['admin'], $this->w['main']->id, 'x1')->postJson('/api/v1/sales', $cart)->assertStatus(422)->assertJsonValidationErrors('excess_settlement');
        $res = $this->as($this->w['admin'], $this->w['main']->id, 'x2')->postJson('/api/v1/sales', $cart + ['excess_settlement' => 'advance'])->assertCreated();
        $excess = $res->json('data.excess_amount');
        $this->assertTrue(bccomp($excess, '0', 2) > 0);
        $this->assertSame($excess, $this->w['customer']->fresh()->advance_balance);
    }

    public function test_sales_return_reverses_amounts_and_holds_stock_for_inspection(): void
    {
        $res = $this->checkout($this->cart([['product_id' => $this->w['bulk']->id, 'gross_weight' => '10.000']]))->assertCreated();
        $sale = Sale::find($res->json('data.id'));
        $item = $sale->items[0];
        $ret = $this->as($this->w['admin'], $this->w['main']->id, 'r1')->postJson("/api/v1/sales/{$sale->id}/returns", [
            'reason' => 'Size issue', 'settlement' => 'credit_note', 'items' => [['sale_item_id' => $item->id, 'net_weight' => '4.000']],
        ])->assertCreated();
        $this->assertSame(bcmul($item->taxable_amount, '0.4', 2), $ret->json('data.taxable_amount'));
        $this->assertSame('partially_returned', $sale->fresh()->status);
        // Cannot return more than sold
        $this->as($this->w['admin'], $this->w['main']->id, 'r2')->postJson("/api/v1/sales/{$sale->id}/returns", [
            'reason' => 'again', 'settlement' => 'credit_note', 'items' => [['sale_item_id' => $item->id, 'net_weight' => '6.500']],
        ])->assertStatus(422);
        // Not sellable until inspection releases it
        $this->assertSame('90.000', StockPool::where('product_id', $this->w['bulk']->id)->first()->net_weight);
        $ri = DB::table('sale_return_items')->first();
        $this->as($this->w['admin'], $this->w['main']->id)->postJson("/api/v1/sales/returns/items/{$ri->id}/inspect", ['result' => 'sellable'])->assertOk();
        $this->assertSame('94.000', StockPool::where('product_id', $this->w['bulk']->id)->first()->net_weight);
    }

    public function test_cancellation_reverses_stock_and_payments(): void
    {
        $tag = $this->w['tags'][0];
        $res = $this->checkout($this->cart([['product_tag_id' => $tag->id]]))->assertCreated();
        $this->as($this->w['admin'], $this->w['main']->id)->postJson('/api/v1/sales/'.$res->json('data.id').'/cancel', ['reason' => 'Customer changed mind'])->assertOk();
        $this->assertSame('in_stock', $tag->fresh()->status);
        $this->assertSame('cancelled', Sale::find($res->json('data.id'))->status);
        $this->assertSame(1, Payment::where('direction', 'out')->where('purpose', 'refund')->count());
        $this->assertSame('0.00', $this->w['customer']->fresh()->balance);
    }

    public function test_profit_uses_historical_cost_and_journal_is_balanced(): void
    {
        $this->checkout($this->cart([['product_tag_id' => $this->w['tags'][0]->id]]))->assertCreated();
        $rep = $this->as($this->w['admin'], $this->w['main']->id)->getJson('/api/v1/reports/profit.invoice')->assertOk()->json('data.rows.0');
        $this->assertSame(bcsub($rep['net_revenue'], $this->w['tags'][0]->cost_amount, 2), bcadd($rep['gross_profit'], '0', 2));
        $unbalanced = DB::select('SELECT journal_entry_id FROM journal_entry_lines GROUP BY journal_entry_id HAVING SUM(debit) <> SUM(credit)');
        $this->assertCount(0, $unbalanced);
    }

    public function test_hold_and_resume_bill_does_not_touch_stock(): void
    {
        $cart = $this->cart([['product_tag_id' => $this->w['tags'][0]->id]]);
        $id = $this->as($this->w['admin'], $this->w['main']->id)->postJson('/api/v1/sales/hold', $cart)->assertCreated()->json('data.id');
        $this->assertSame('in_stock', $this->w['tags'][0]->fresh()->status);
        $this->as($this->w['admin'], $this->w['main']->id)->getJson("/api/v1/sales/{$id}/resume")->assertOk()->assertJsonPath('data.input.items.0.product_tag_id', $this->w['tags'][0]->id);
    }

    public function test_cash_register_closing_is_accurate(): void
    {
        $cart = $this->cart([['product_id' => $this->w['bulk']->id, 'gross_weight' => '1.000']]);
        $net = $this->preview($cart)['totals']['net_payable'];
        $this->as($this->w['admin'], $this->w['main']->id, 'c1')->postJson('/api/v1/sales', $cart + ['payments' => [['method' => 'cash', 'amount' => $net]]])->assertCreated();
        $expected = bcadd('10000', $net, 2);
        $this->as($this->w['admin'], $this->w['main']->id)->getJson('/api/v1/cash-registers')->assertOk()->assertJsonPath('data.my_session.expected_cash', $expected);
        $this->as($this->w['admin'], $this->w['main']->id)->postJson('/api/v1/cash-registers/close', ['counted_cash' => $expected])->assertOk()->assertJsonPath('data.status', 'closed');
    }

    public function test_cash_shortage_needs_manager_approval(): void
    {
        $manager = $this->staff($this->w, 'Branch Manager', [$this->w['main']->id]);
        $res = $this->as($this->w['admin'], $this->w['main']->id)->postJson('/api/v1/cash-registers/close', ['counted_cash' => '9900', 'notes' => 'short'])->assertOk();
        $this->assertSame('closing_pending', $res->json('data.status'));
        $req = ApprovalRequest::where('type', 'register_close')->firstOrFail();
        $this->as($manager, $this->w['main']->id)->postJson("/api/v1/approvals/{$req->id}/decide", ['decision' => 'approve', 'note' => 'ok'])->assertOk();
        $this->assertSame('closed', DB::table('cash_register_sessions')->where('id', $res->json('data.id'))->value('status'));
    }
}
