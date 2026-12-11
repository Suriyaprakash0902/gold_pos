<?php

namespace Tests\Feature;

use App\Models\InventoryMovement;
use App\Models\JournalEntryLine;
use App\Models\Product;
use App\Models\Purity;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockPool;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Quick Sale of an item that has no stock entry: product auto-created, stock in + out, books and reports consistent. */
class QuickSaleNewItemTest extends TestCase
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

    private function item(array $over = []): array
    {
        return array_merge([
            'new_product' => true, 'item_name' => 'Antique Haram', 'purity_id' => $this->w['bulk']->purity_id,
            'category_id' => $this->w['bulk']->category_id, 'gross_weight' => '8.000', 'stone_weight' => '0',
            'va_type' => 'percent', 'va_value' => '10', 'making_type' => 'none', 'cost_rate' => '7000',
        ], $over);
    }

    private function sell(array $item, string $idem)
    {
        $p = $this->api()->postJson('/api/v1/sales/preview', ['sale_type' => 'quick', 'items' => [$item]])->assertOk()->json('data');

        return [$p, $this->api($idem)->postJson('/api/v1/sales/quick', ['items' => [$item], 'payments' => [['method' => 'cash', 'amount' => $p['totals']['net_payable']]]])];
    }

    private function accountBalance(string $code): string
    {
        return (string) DB::table('journal_entry_lines as l')->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('a.tenant_id', $this->w['tenant']->id)->where('a.code', $code)
            ->selectRaw('COALESCE(SUM(l.debit - l.credit), 0) AS b')->value('b');
    }

    public function test_item_without_stock_is_created_stocked_in_and_sold(): void
    {
        $productsBefore = Product::count();
        $inventoryBefore = $this->accountBalance('1200');

        // Preview writes nothing.
        $p = $this->api()->postJson('/api/v1/sales/preview', ['sale_type' => 'quick', 'items' => [$this->item()]])->assertOk()->json('data');
        $this->assertTrue($p['lines'][0]['new_item']);
        $this->assertSame([], $p['warnings']);
        $this->assertSame($productsBefore, Product::count());

        [, $res] = $this->sell($this->item(), 'n1');
        $res->assertCreated();
        $sale = Sale::find($res->json('data.id'));

        // Product created once (bulk, right purity/category) and reused on the next sale.
        $product = Product::where('name', 'Antique Haram')->sole();
        $this->assertSame('bulk', $product->stock_type);
        $this->assertSame($this->w['bulk']->category_id, $product->category_id);
        $this->sell($this->item(['item_name' => 'antique haram', 'gross_weight' => '2.000']), 'n2')[1]->assertCreated();
        $this->assertSame(1, Product::where('name', 'Antique Haram')->count());

        // Stock: in (opening) and out (sale) – nothing left over.
        $item = SaleItem::where('sale_id', $sale->id)->sole();
        $this->assertSame($product->id, $item->product_id);
        $this->assertSame('56000.00', $item->cost_amount); // 8 g x 7000
        $this->assertSame('56000.00', $sale->cogs_amount);
        $moves = InventoryMovement::where('reference_type', 'sale')->where('reference_id', $sale->id)->orderBy('id')->pluck('movement_type')->all();
        $this->assertSame(['opening', 'sale_out'], $moves);
        $pool = StockPool::where('product_id', $product->id)->sole();
        $this->assertSame('0.000', $pool->net_weight);

        // Books: inventory account unchanged overall (in then out), opening credited to capital, everything balances.
        $this->assertSame((string) $inventoryBefore, $this->accountBalance('1200'));
        $t = JournalEntryLine::selectRaw('COALESCE(SUM(debit),0) d, COALESCE(SUM(credit),0) c')->first();
        $this->assertSame((string) $t->d, (string) $t->c);

        // Sales report picks it up like any other sale.
        $day = now('Asia/Kolkata')->toDateString();
        $rows = collect($this->api()->getJson("/api/v1/reports/sales.product?from={$day}&to={$day}")->assertOk()->json('data.rows') ?? $this->api()->getJson("/api/v1/reports/sales.product?from={$day}&to={$day}")->json('data'));
        $this->assertTrue($rows->contains(fn ($r) => ($r['product'] ?? null) === 'Antique Haram'), 'new item appears in product-wise sales report');

        // Cancelling returns the piece to stock.
        $this->api()->postJson("/api/v1/sales/{$sale->id}/cancel", ['reason' => 'Customer changed mind'])->assertOk();
        $this->assertSame('8.000', StockPool::where('product_id', $product->id)->sole()->net_weight);
    }

    public function test_cost_defaults_to_buying_rate_and_validation(): void
    {
        [, $res] = $this->sell($this->item(['cost_rate' => null, 'item_name' => 'Kids bangle']), 'n3');
        $res->assertCreated();
        $item = SaleItem::where('sale_id', $res->json('data.id'))->sole();
        $this->assertTrue((float) $item->cost_amount > 0, 'cost from buying rate');

        // Missing name / category are rejected.
        $this->api()->postJson('/api/v1/sales/preview', ['sale_type' => 'quick', 'items' => [$this->item(['item_name' => ''])]])->assertStatus(422);
        $this->api()->postJson('/api/v1/sales/preview', ['sale_type' => 'quick', 'items' => [$this->item(['category_id' => null])]])->assertStatus(422);

        // Silver category with a gold purity is rejected.
        $silverPurity = Purity::where('metal_id', $this->w['silver']->id)->value('id');
        $this->api()->postJson('/api/v1/sales/preview', ['sale_type' => 'quick', 'items' => [$this->item(['purity_id' => $silverPurity])]])->assertStatus(422);

        // Not allowed in the normal POS bill.
        $this->api()->postJson('/api/v1/sales/preview', ['items' => [$this->item()]])->assertStatus(422);
        $this->api('n4')->postJson('/api/v1/sales', ['items' => [$this->item()], 'payments' => [['method' => 'cash', 'amount' => '1']]])->assertStatus(422);
    }
}
