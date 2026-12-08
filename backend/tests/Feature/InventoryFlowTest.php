<?php

namespace Tests\Feature;

use App\Models\ApprovalRequest;
use App\Models\ExchangeTransaction;
use App\Models\InventoryBalance;
use App\Models\ProductTag;
use App\Models\Purchase;
use App\Models\StockAdjustment;
use App\Models\StockPool;
use App\Models\StockTransfer;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InventoryFlowTest extends TestCase
{
    public function test_purchase_increases_stock_and_supplier_balance(): void
    {
        $w = $this->world();
        $p = Purchase::find($w['purchase']->id);
        $this->assertSame('finalized', $p->status);
        $this->assertSame($p->total_amount, $w['supplier']->fresh()->balance);
        $this->assertSame('100.000', StockPool::where('product_id', $w['bulk']->id)->first()->net_weight);
        $this->assertSame(2, ProductTag::where('product_id', $w['tagged']->id)->where('status', 'in_stock')->count());
    }

    public function test_duplicate_supplier_invoice_is_rejected(): void
    {
        $w = $this->world();
        $body = ['supplier_id' => $w['supplier']->id, 'supplier_invoice_no' => 'INV-77', 'action' => 'draft',
            'items' => [['product_id' => $w['bulk']->id, 'gross_weight' => '1', 'rate' => '7000']]];
        $this->as($w['admin'], $w['main']->id, 'p1')->postJson('/api/v1/purchases', $body)->assertCreated();
        $this->as($w['admin'], $w['main']->id, 'p2')->postJson('/api/v1/purchases', $body)->assertStatus(422)->assertJsonValidationErrors('supplier_invoice_no');
    }

    public function test_purchase_by_non_approver_waits_for_approval(): void
    {
        $w = $this->world();
        $inv = $this->staff($w, 'Inventory Manager', [$w['main']->id]);
        $buyer = $this->staff($w, 'Accountant', [$w['main']->id]);
        // Give accountant purchases.create via a custom role without approve.
        $role = \App\Models\Role::create(['name' => 'Buyer', 'max_discount_percent' => 0, 'max_rate_override_percent' => 0]);
        foreach (['purchases.view', 'purchases.create'] as $k) {
            \App\Models\RolePermission::create(['role_id' => $role->id, 'permission_id' => \App\Models\Permission::where('key', $k)->value('id')]);
        }
        \App\Models\UserRoleAssignment::create(['user_id' => $buyer->id, 'role_id' => $role->id]);
        $buyer->bumpPermissionsVersion();
        $res = $this->as($buyer, $w['main']->id, 'pa1')->postJson('/api/v1/purchases', ['supplier_id' => $w['supplier']->id, 'action' => 'finalize',
            'items' => [['product_id' => $w['bulk']->id, 'gross_weight' => '10', 'rate' => '7000']]])->assertCreated();
        $this->assertSame('pending_approval', $res->json('data.status'));
        $this->assertSame('100.000', StockPool::where('product_id', $w['bulk']->id)->first()->net_weight);
        $req = ApprovalRequest::where('type', 'purchase')->firstOrFail();
        $this->as($inv, $w['main']->id)->postJson("/api/v1/approvals/{$req->id}/decide", ['decision' => 'approve'])->assertStatus(403); // no purchases.approve
        $this->as($w['admin'], $w['main']->id)->postJson("/api/v1/approvals/{$req->id}/decide", ['decision' => 'approve', 'note' => 'checked'])->assertOk();
        $this->assertSame('110.000', StockPool::where('product_id', $w['bulk']->id)->first()->net_weight);
    }

    public function test_stock_transfer_full_workflow_reconciles(): void
    {
        $w = $this->world();
        $tag = $w['tags'][0];
        $manager = $this->staff($w, 'Branch Manager', [$w['main']->id]);
        $t = $this->as($w['admin'], $w['main']->id, 'tr1')->postJson('/api/v1/stock-transfers', [
            'to_location_id' => $w['branch']->id, 'submit' => true, 'reason' => 'Branch needs stock',
            'items' => [['product_tag_id' => $tag->id], ['product_id' => $w['bulk']->id, 'gross_weight' => '20', 'net_weight' => '20']],
        ])->assertCreated();
        $id = $t->json('data.id');
        $this->as($w['admin'], $w['main']->id)->postJson("/api/v1/stock-transfers/{$id}/dispatch")->assertStatus(422); // not approved yet
        $req = ApprovalRequest::where('type', 'stock_transfer')->firstOrFail();
        $this->as($manager, $w['main']->id)->postJson("/api/v1/approvals/{$req->id}/decide", ['decision' => 'approve', 'note' => 'ok'])->assertOk();
        $this->as($w['admin'], $w['main']->id)->postJson("/api/v1/stock-transfers/{$id}/dispatch")->assertOk();

        // In transit: counted at neither location.
        $this->assertSame('in_transit', $tag->fresh()->status);
        $this->assertSame('80.000', StockPool::where('product_id', $w['bulk']->id)->where('location_id', $w['main']->id)->first()->net_weight);
        $this->assertNull(StockPool::withoutGlobalScopes()->where('product_id', $w['bulk']->id)->where('location_id', $w['branch']->id)->first());

        // Source-only user cannot receive at destination.
        $this->as($manager, $w['main']->id)->postJson("/api/v1/stock-transfers/{$id}/receive")->assertStatus(403);
        $this->as($w['admin'], $w['branch']->id)->postJson("/api/v1/stock-transfers/{$id}/receive")->assertOk();
        $tag->refresh();
        $this->assertSame('in_stock', $tag->status);
        $this->assertSame($w['branch']->id, (int) $tag->location_id);
        $this->assertSame('20.000', StockPool::where('product_id', $w['bulk']->id)->where('location_id', $w['branch']->id)->first()->net_weight);
        // Total tenant stock unchanged; cost carried over.
        $total = InventoryBalance::where('product_id', $w['bulk']->id)->sum('net_weight');
        $this->assertEquals(100.0, (float) $total);
        $this->assertEquals(0.0, (float) DB::table('inventory_movements')->where('reference_type', 'stock_transfer')->where('stock_bucket', 'in_transit')->sum('net_weight'));
        $this->assertSame('completed', StockTransfer::find($id)->status);
    }

    public function test_stock_adjustment_needs_approval_and_writes_ledger(): void
    {
        $w = $this->world();
        $inv = $this->staff($w, 'Inventory Manager', [$w['main']->id]);
        $res = $this->as($inv, $w['main']->id, 'adj1')->postJson('/api/v1/stock-adjustments', [
            'adjustment_type' => 'loss', 'reason' => 'Melting loss on repair', 'items' => [['product_id' => $w['bulk']->id, 'net_weight' => '0.500', 'gross_weight' => '0.500']],
        ])->assertCreated();
        $this->assertSame('pending', $res->json('data.status'));
        $this->assertSame('100.000', StockPool::where('product_id', $w['bulk']->id)->first()->net_weight);
        $req = ApprovalRequest::where('type', 'stock_adjustment')->firstOrFail();
        $this->as($inv, $w['main']->id)->postJson("/api/v1/approvals/{$req->id}/decide", ['decision' => 'approve'])->assertStatus(403); // maker ≠ checker
        $this->as($w['admin'], $w['main']->id)->postJson("/api/v1/approvals/{$req->id}/decide", ['decision' => 'approve', 'note' => 'verified'])->assertOk();
        $this->assertSame('99.500', StockPool::where('product_id', $w['bulk']->id)->first()->net_weight);
        $this->assertSame('approved', StockAdjustment::first()->status);
        $this->assertSame(1, DB::table('inventory_movements')->where('movement_type', 'adjustment_out')->count());
    }

    public function test_rejected_adjustment_changes_nothing(): void
    {
        $w = $this->world();
        $inv = $this->staff($w, 'Inventory Manager', [$w['main']->id]);
        $this->as($inv, $w['main']->id, 'adj2')->postJson('/api/v1/stock-adjustments', [
            'adjustment_type' => 'damage', 'reason' => 'Broken clasp', 'items' => [['product_tag_id' => $w['tags'][0]->id]],
        ])->assertCreated();
        $req = ApprovalRequest::where('type', 'stock_adjustment')->firstOrFail();
        $this->as($w['admin'], $w['main']->id)->postJson("/api/v1/approvals/{$req->id}/decide", ['decision' => 'reject', 'note' => 'Repairable'])->assertOk();
        $this->assertSame('in_stock', $w['tags'][0]->fresh()->status);
        $this->assertSame('rejected', StockAdjustment::first()->status);
    }

    public function test_standalone_exchange_above_limit_requires_approval_then_settles(): void
    {
        $w = $this->world();
        $cashier = $this->staff($w, 'Cashier', [$w['main']->id]);
        $res = $this->as($cashier, $w['main']->id, 'ex1')->postJson('/api/v1/exchanges', [
            'customer_id' => $w['customer']->id, 'items' => [['metal_id' => $w['gold']->id, 'gross_weight' => '20', 'tested_fineness' => '916', 'description' => 'Old bangles']],
        ])->assertCreated();
        $ex = ExchangeTransaction::find($res->json('data.id'));
        $this->assertSame('pending_approval', $ex->status); // > ₹1,00,000 default limit
        $this->assertSame(0, DB::table('old_metal_batches')->count());
        $req = ApprovalRequest::where('type', 'exchange')->firstOrFail();
        $this->as($w['admin'], $w['main']->id)->postJson("/api/v1/approvals/{$req->id}/decide", ['decision' => 'approve', 'note' => 'Purity verified'])->assertOk();
        $this->assertSame('approved', $ex->fresh()->status);
        $this->assertSame(1, DB::table('old_metal_batches')->count());
        $this->as($cashier, $w['main']->id, 'ex2')->postJson("/api/v1/exchanges/{$ex->id}/settle", ['method' => 'advance'])->assertOk();
        $this->assertSame($ex->credit_amount, $w['customer']->fresh()->advance_balance);
        $this->assertSame('settled', $ex->fresh()->status);
    }

    public function test_purity_change_updates_rate_and_only_metal_purities_listed(): void
    {
        $w = $this->world();
        $m = $this->as($w['admin'], $w['main']->id)->getJson('/api/v1/masters')->assertOk()->json('data');
        $goldPurities = array_column(array_filter($m['purities'], fn ($p) => $p['metal_id'] === $w['gold']->id), 'label');
        $silverPurities = array_column(array_filter($m['purities'], fn ($p) => $p['metal_id'] === $w['silver']->id), 'label');
        $this->assertSame(['24K', '22K', '20K', '18K', '16K', '14K', '9K'], array_values($goldPurities));
        $this->assertSame(['999', '925', '800'], array_values($silverPurities));
        $p22 = collect($m['purities'])->firstWhere('label', '22K');
        $p18 = collect($m['purities'])->firstWhere('label', '18K');
        $this->assertSame('7200.000000', $this->as($w['admin'], $w['main']->id)->getJson('/api/v1/metal-rates/resolve?purity_id='.$p22['id'])->json('data.rate_per_gram'));
        // 18K has no own rate → derived once from 24K: 7850 × 750 / 999
        $r18 = $this->as($w['admin'], $w['main']->id)->getJson('/api/v1/metal-rates/resolve?purity_id='.$p18['id'])->json('data');
        $this->assertSame('derived', $r18['source']);
        $this->assertSame(bcdiv(bcmul('7850', '750', 10), '999', 6), $r18['rate_per_gram']);
    }

    public function test_location_rate_overrides_business_rate(): void
    {
        $w = $this->world();
        $p22 = \App\Models\Purity::where('metal_id', $w['gold']->id)->where('label', '22K')->first();
        $this->as($w['admin'], $w['main']->id)->postJson('/api/v1/metal-rates', ['location_id' => $w['branch']->id,
            'entries' => [['purity_id' => $p22->id, 'rate_type' => 'sell', 'input_unit' => '10g', 'input_value' => '72500']]])->assertCreated();
        $this->assertSame('7250.000000', $this->as($w['admin'], $w['branch']->id)->getJson('/api/v1/metal-rates/resolve?purity_id='.$p22->id)->json('data.rate_per_gram'));
        $this->assertSame('7200.000000', $this->as($w['admin'], $w['main']->id)->getJson('/api/v1/metal-rates/resolve?purity_id='.$p22->id)->json('data.rate_per_gram'));
    }

    public function test_billing_blocked_without_valid_rate(): void
    {
        $w = $this->world();
        $plat = \App\Models\Metal::create(['code' => 'platinum', 'name' => 'Platinum', 'is_active' => true]);
        $cat = \App\Models\Category::create(['metal_id' => $plat->id, 'name' => 'Ring', 'is_active' => true]);
        $pur = \App\Models\Purity::create(['metal_id' => $plat->id, 'label' => 'PT950', 'fineness' => '950', 'conversion_factor' => '0.95', 'is_active' => true]);
        $prod = \App\Models\Product::create(['name' => 'Platinum band', 'sku' => 'PT-'.uniqid(), 'metal_id' => $plat->id, 'category_id' => $cat->id,
            'purity_id' => $pur->id, 'stock_type' => 'bulk', 'va_type' => 'none', 'making_type' => 'none', 'status' => 'active']);
        $this->as($w['admin'], $w['main']->id)->postJson('/api/v1/sales/preview', ['items' => [['product_id' => $prod->id, 'gross_weight' => '5']]])
            ->assertStatus(422)->assertJsonValidationErrors('rate');
    }
}
