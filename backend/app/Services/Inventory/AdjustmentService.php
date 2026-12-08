<?php

namespace App\Services\Inventory;

use App\Models\InventoryBalance;
use App\Models\Product;
use App\Models\ProductTag;
use App\Models\StockAdjustment;
use App\Models\StockAdjustmentItem;
use App\Models\StockCount;
use App\Models\StockCountItem;
use App\Models\StockPool;
use App\Models\User;
use App\Services\Access\AccessService;
use App\Services\Approvals\ApprovalService;
use App\Services\Audit\AuditService;
use App\Services\Finance\JournalService;
use App\Services\Pricing\PricingEngine;
use App\Services\Support\NumberService;
use App\Support\Decimal\Dec;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Stock adjustments are never direct edits: request → approval → ledger movements.
 */
class AdjustmentService
{
    public function __construct(
        private TenantContext $ctx,
        private InventoryService $inventory,
        private AccessService $access,
        private NumberService $numbers,
        private AuditService $audit,
        private JournalService $journal,
        private PricingEngine $engine,
    ) {}

    public function create(array $input, User $user): StockAdjustment
    {
        return DB::transaction(function () use ($input, $user) {
            $type = $input['adjustment_type'];
            $loc = $this->ctx->requireLocation();
            $adj = StockAdjustment::create([
                'adjustment_number' => $this->numbers->next('adjustment'), 'adjustment_type' => $type, 'status' => 'pending',
                'reason' => $input['reason'], 'requested_by' => $user->id, 'stock_count_id' => $input['stock_count_id'] ?? null,
            ]);
            $totalCost = '0';
            foreach ($input['items'] as $i => $it) {
                $p = Product::with('purity')->findOrFail($it['product_id'] ?? ProductTag::findOrFail($it['product_tag_id'])->product_id);
                if (in_array($type, ['loss', 'damage'], true)) {
                    if ($p->stock_type === 'tagged') {
                        $tag = ProductTag::where('location_id', $loc)->where('status', 'in_stock')->find($it['product_tag_id'] ?? 0);
                        if (! $tag) {
                            throw ValidationException::withMessages(["items.{$i}.product_tag_id" => 'Select an in-stock tag.']);
                        }
                        $row = ['product_tag_id' => $tag->id, 'quantity' => '1', 'gross_weight' => $tag->gross_weight, 'net_weight' => $tag->net_weight, 'fine_weight' => $tag->fine_weight, 'cost_amount' => $tag->cost_amount];
                    } else {
                        $w = $this->engine->weights($it['gross_weight'] ?? $it['net_weight'], '0', Dec::sub($it['gross_weight'] ?? $it['net_weight'], $it['net_weight']), $p->purity->fineness);
                        $pool = StockPool::where('location_id', $loc)->where('product_id', $p->id)->first();
                        $cost = ($pool && Dec::gt($pool->net_weight, '0')) ? Dec::money(Dec::mul($w['net_weight'], Dec::div($pool->cost_amount, $pool->net_weight))) : '0';
                        $row = ['quantity' => $it['quantity'] ?? '1', 'gross_weight' => $w['gross_weight'], 'net_weight' => $w['net_weight'], 'fine_weight' => $w['fine_weight'], 'cost_amount' => $cost];
                    }
                } else { // gain / opening
                    $w = $this->engine->weights($it['gross_weight'], $it['stone_weight'] ?? '0', $it['other_weight'] ?? '0', $p->purity->fineness);
                    $row = ['quantity' => $p->stock_type === 'tagged' ? '1' : ($it['quantity'] ?? '1'), 'gross_weight' => $w['gross_weight'],
                        'net_weight' => $w['net_weight'], 'fine_weight' => $w['fine_weight'], 'cost_amount' => Dec::money($it['cost_amount'] ?? '0')];
                    if ($p->stock_type === 'tagged') {
                        if (empty($it['tag_number']) || ProductTag::where('tag_number', $it['tag_number'])->exists()) {
                            throw ValidationException::withMessages(["items.{$i}.tag_number" => 'Enter a new unique tag number.']);
                        }
                        $row['tag_payload'] = ['tag_number' => $it['tag_number'], 'huid' => $it['huid'] ?? null, 'stone_weight' => $w['stone_weight'], 'other_weight' => $w['other_weight']];
                    }
                }
                $tagPayload = $row['tag_payload'] ?? null;
                unset($row['tag_payload']);
                $item = StockAdjustmentItem::create(['stock_adjustment_id' => $adj->id, 'product_id' => $p->id] + $row);
                if ($tagPayload) {
                    // stash tag details in the approval payload
                    $input['_tags'][$item->id] = $tagPayload;
                }
                $totalCost = Dec::add($totalCost, $row['cost_amount']);
            }
            $this->audit->log('stock_adjustment.requested', $adj, null, ['type' => $type, 'cost' => $totalCost], $input['reason']);

            if ($this->access->has($user, 'inventory.approve_adjustment') && ! empty($input['auto_approve'])) {
                $this->apply($adj, $user, $input['_tags'] ?? []);
            } else {
                app(ApprovalService::class)->request('stock_adjustment', ucfirst($type)." adjustment {$adj->adjustment_number}", $input['reason'],
                    ['adjustment_id' => $adj->id, 'tags' => $input['_tags'] ?? []], $adj, Dec::money($totalCost));
            }

            return $adj->fresh('items');
        });
    }

    /** Approval handler: write movements & journal. */
    public function apply(StockAdjustment $adj, User $approver, array $tags = []): void
    {
        $adj = StockAdjustment::whereKey($adj->id)->lockForUpdate()->firstOrFail();
        if ($adj->status !== 'pending') {
            throw ValidationException::withMessages(['status' => 'Adjustment already decided.']);
        }
        $ref = ['reference_type' => 'stock_adjustment', 'reference_id' => $adj->id, 'notes' => $adj->reason];
        $total = '0';
        foreach (StockAdjustmentItem::where('stock_adjustment_id', $adj->id)->get() as $it) {
            $p = Product::findOrFail($it->product_id);
            if (in_array($adj->adjustment_type, ['loss', 'damage'], true)) {
                if ($it->product_tag_id) {
                    $tag = $this->inventory->lockAvailableTag((int) $it->product_tag_id, (int) $adj->location_id);
                    $this->inventory->tagOut($tag, $adj->adjustment_type === 'damage' ? 'damaged' : 'written_off', $adj->adjustment_type === 'damage' ? 'damage' : 'adjustment_out', $ref, $adj->adjustment_type === 'damage' ? 'damaged' : null);
                    $cost = $tag->cost_amount;
                } else {
                    $cost = $this->inventory->takeFromPool($p, (int) $adj->location_id, $it->only(['quantity', 'gross_weight', 'net_weight', 'fine_weight']), $adj->adjustment_type === 'damage' ? 'damage' : 'adjustment_out', $ref)['cost_amount'];
                }
                $it->forceFill(['cost_amount' => $cost])->save();
                $total = Dec::add($total, $cost);
            } else {
                $type = $adj->adjustment_type === 'opening' ? 'opening' : 'adjustment_in';
                if ($p->stock_type === 'tagged') {
                    $t = $tags[$it->id] ?? $tags[(string) $it->id] ?? null;
                    if (! $t) {
                        throw ValidationException::withMessages(['items' => 'Tag details missing for tagged item.']);
                    }
                    $tag = $this->inventory->createTag($p, (int) $adj->location_id, [
                        'tag_number' => $t['tag_number'], 'barcode' => $t['tag_number'], 'huid' => $t['huid'] ?? null,
                        'gross_weight' => $it->gross_weight, 'stone_weight' => $t['stone_weight'] ?? '0', 'other_weight' => $t['other_weight'] ?? '0',
                        'net_weight' => $it->net_weight, 'fine_weight' => $it->fine_weight, 'cost_amount' => $it->cost_amount,
                    ], $type, $ref);
                    $it->forceFill(['product_tag_id' => $tag->id])->save();
                } else {
                    $this->inventory->addToPool($p, (int) $adj->location_id, $it->only(['quantity', 'gross_weight', 'net_weight', 'fine_weight']), $it->cost_amount, $type, $ref);
                }
                $total = Dec::add($total, $it->cost_amount);
            }
        }
        $adj->forceFill(['status' => 'approved', 'approved_by' => $approver->id, 'approved_at' => now()])->save();
        $lines = match ($adj->adjustment_type) {
            'loss', 'damage' => [['5100', $total, '0', 'Stock loss'], ['1200', '0', $total]],
            'opening' => [['1200', $total, '0', 'Opening stock'], ['3000', '0', $total]],
            default => [['1200', $total, '0', 'Stock gain'], ['4910', '0', $total]],
        };
        $this->journal->post("Stock adjustment {$adj->adjustment_number}", 'stock_adjustment', $adj->id, $lines, (int) $adj->location_id);
        $this->audit->log('stock_adjustment.approved', $adj, ['status' => 'pending'], ['status' => 'approved']);
    }

    public function reject(StockAdjustment $adj, User $approver, ?string $note): void
    {
        StockAdjustment::whereKey($adj->id)->where('status', 'pending')->update(['status' => 'rejected', 'approved_by' => $approver->id, 'decision_note' => $note, 'updated_at' => now()]);
    }

    // ------------------------------------------------------------------ physical stock count

    public function openCount(?string $notes, User $user): StockCount
    {
        return DB::transaction(function () use ($notes, $user) {
            $sc = StockCount::create(['count_number' => $this->numbers->next('count'), 'status' => 'open', 'notes' => $notes, 'created_by' => $user->id]);
            foreach (InventoryBalance::atCurrentLocation()->where('quantity', '>', 0)->get() as $b) {
                StockCountItem::create(['stock_count_id' => $sc->id, 'product_id' => $b->product_id, 'system_quantity' => $b->quantity, 'system_net_weight' => $b->net_weight]);
            }

            return $sc->load('items.product:id,name,sku,stock_type');
        });
    }

    /** Record counts: [{product_id, counted_quantity, counted_net_weight, scanned_tags[]}] */
    public function recordCount(StockCount $sc, array $rows): StockCount
    {
        if ($sc->status !== 'open') {
            throw ValidationException::withMessages(['status' => 'Count is not open.']);
        }
        DB::transaction(function () use ($sc, $rows) {
            foreach ($rows as $r) {
                $item = StockCountItem::firstOrNew(['stock_count_id' => $sc->id, 'product_id' => $r['product_id']]);
                if (! empty($r['scanned_tags'])) {
                    $tags = ProductTag::where('location_id', $sc->location_id)->where('product_id', $r['product_id'])->whereIn('tag_number', $r['scanned_tags'])->get();
                    $r['counted_quantity'] = (string) $tags->count();
                    $r['counted_net_weight'] = Dec::weight($tags->reduce(fn ($c, $t) => Dec::add($c, $t->net_weight), '0'));
                }
                $item->forceFill([
                    'counted_quantity' => $r['counted_quantity'] ?? null, 'counted_net_weight' => $r['counted_net_weight'] ?? null,
                    'scanned_tags' => $r['scanned_tags'] ?? [],
                ])->save();
            }
        });

        return $sc->fresh('items.product:id,name,sku,stock_type');
    }

    public function submitCount(StockCount $sc, User $user): StockCount
    {
        if ($sc->status !== 'open') {
            throw ValidationException::withMessages(['status' => 'Count is not open.']);
        }
        $sc->forceFill(['status' => 'submitted', 'submitted_by' => $user->id, 'submitted_at' => now()])->save();
        $variance = StockCountItem::where('stock_count_id', $sc->id)->get()->filter(fn ($i) => $i->counted_net_weight !== null && Dec::cmp($i->counted_net_weight, $i->system_net_weight) !== 0)->count();
        app(ApprovalService::class)->request('stock_count', "Stock count {$sc->count_number} – {$variance} variance line(s)", $sc->notes ?: 'Physical stock verification', ['stock_count_id' => $sc->id], $sc);

        return $sc;
    }
}
