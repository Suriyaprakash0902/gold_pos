<?php

namespace App\Services\Inventory;

use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\ProductTag;
use App\Models\StockPool;
use App\Support\Decimal\Dec;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Every stock change goes through here: row locks, immutable movement ledger, balance projection.
 * All public methods MUST be called inside an open DB transaction.
 */
class InventoryService
{
    public function __construct(private TenantContext $ctx) {}

    private function assertInTransaction(): void
    {
        if (DB::transactionLevel() < 1) {
            throw new RuntimeException('Inventory operations require an open transaction.');
        }
    }

    // ------------------------------------------------------------------ locking

    /** Lock a tagged item that must be available at $locationId. */
    public function lockAvailableTag(int $tagId, int $locationId, array $allowedStatuses = ['in_stock']): ProductTag
    {
        $this->assertInTransaction();
        $tag = ProductTag::whereKey($tagId)->lockForUpdate()->first();
        if (! $tag || (int) $tag->location_id !== $locationId) {
            throw ValidationException::withMessages(['product_tag_id' => 'Tag not found at this location.']);
        }
        if (! in_array($tag->status, $allowedStatuses, true)) {
            throw ValidationException::withMessages(['product_tag_id' => "Tag {$tag->tag_number} is not available (status: {$tag->status})."]);
        }

        return $tag;
    }

    public function lockPool(int $productId, int $locationId, bool $create = false): ?StockPool
    {
        $this->assertInTransaction();
        if ($create) {
            DB::statement(
                'INSERT INTO stock_pools (tenant_id, location_id, product_id, created_at, updated_at) VALUES (?, ?, ?, now(), now())
                 ON CONFLICT (tenant_id, location_id, product_id) DO NOTHING',
                [$this->ctx->requireTenant(), $locationId, $productId]
            );
        }

        return StockPool::where('product_id', $productId)->where('location_id', $locationId)->lockForUpdate()->first();
    }

    // ------------------------------------------------------------------ bulk pools

    /**
     * Take metal from a bulk pool. Returns the weighted-average cost removed.
     */
    public function takeFromPool(Product $product, int $locationId, array $w, string $type, array $ref): array
    {
        $pool = $this->lockPool($product->id, $locationId);
        $qty = Dec::of($w['quantity'] ?? '1');
        $net = Dec::of($w['net_weight']);
        if (! $pool || Dec::lt($pool->net_weight, $net) || Dec::lt($pool->quantity, $qty)) {
            $avail = $pool ? "{$pool->net_weight} g / {$pool->quantity} pcs" : '0 g';
            throw ValidationException::withMessages(['stock' => "Insufficient stock for {$product->name}. Available: {$avail}."]);
        }
        $cost = $this->proportionalCost($pool, $net, $qty);
        $gross = Dec::min($pool->gross_weight, $w['gross_weight'] ?? $net);
        $fine = Dec::min($pool->fine_weight, $w['fine_weight'] ?? '0');

        $pool->forceFill([
            'quantity' => Dec::sub($pool->quantity, $qty),
            'gross_weight' => Dec::weight(Dec::sub($pool->gross_weight, $gross)),
            'net_weight' => Dec::weight(Dec::sub($pool->net_weight, $net)),
            'fine_weight' => Dec::weight(Dec::sub($pool->fine_weight, $fine)),
            'cost_amount' => Dec::money(Dec::sub($pool->cost_amount, $cost)),
        ])->save();

        $delta = ['quantity' => Dec::neg($qty), 'gross_weight' => Dec::neg($gross), 'net_weight' => Dec::neg($net), 'fine_weight' => Dec::neg($fine), 'cost_amount' => Dec::neg($cost)];
        $this->balance($product, $locationId, $delta);
        $this->movement($product, $locationId, $type, $delta, $ref + ['stock_pool_id' => $pool->id]);

        return ['stock_pool_id' => $pool->id, 'cost_amount' => $cost];
    }

    public function addToPool(Product $product, int $locationId, array $w, string $cost, string $type, array $ref, string $bucket = 'available'): StockPool
    {
        $pool = $this->lockPool($product->id, $locationId, true);
        $pool->forceFill([
            'quantity' => Dec::add($pool->quantity, $w['quantity'] ?? '1'),
            'gross_weight' => Dec::weight(Dec::add($pool->gross_weight, $w['gross_weight'])),
            'net_weight' => Dec::weight(Dec::add($pool->net_weight, $w['net_weight'])),
            'fine_weight' => Dec::weight(Dec::add($pool->fine_weight, $w['fine_weight'])),
            'cost_amount' => Dec::money(Dec::add($pool->cost_amount, $cost)),
        ])->save();
        $delta = ['quantity' => $w['quantity'] ?? '1', 'gross_weight' => $w['gross_weight'], 'net_weight' => $w['net_weight'], 'fine_weight' => $w['fine_weight'], 'cost_amount' => $cost];
        $this->balance($product, $locationId, $delta);
        $this->movement($product, $locationId, $type, $delta, $ref + ['stock_pool_id' => $pool->id], $bucket);

        return $pool;
    }

    private function proportionalCost(StockPool $pool, string $net, string $qty): string
    {
        if (Dec::cmp($net, $pool->net_weight) === 0 && Dec::cmp($qty, $pool->quantity) === 0) {
            return Dec::money($pool->cost_amount); // last piece takes the residue
        }
        if (Dec::gt($pool->net_weight, '0')) {
            return Dec::money(Dec::mul($net, Dec::div($pool->cost_amount, $pool->net_weight)));
        }
        if (Dec::gt($pool->quantity, '0')) {
            return Dec::money(Dec::mul($qty, Dec::div($pool->cost_amount, $pool->quantity)));
        }

        return '0.00';
    }

    // ------------------------------------------------------------------ tags

    public function createTag(Product $product, int $locationId, array $attrs, string $type, array $ref): ProductTag
    {
        $this->assertInTransaction();
        $tag = new ProductTag();
        $tag->forceFill(array_merge($attrs, ['product_id' => $product->id, 'location_id' => $locationId, 'status' => $attrs['status'] ?? 'in_stock']))->save();
        $delta = ['quantity' => '1', 'gross_weight' => $tag->gross_weight, 'net_weight' => $tag->net_weight, 'fine_weight' => $tag->fine_weight, 'cost_amount' => $tag->cost_amount];
        if ($tag->status === 'in_stock') {
            $this->balance($product, $locationId, $delta);
        }
        $this->movement($product, $locationId, $type, $delta, $ref + ['product_tag_id' => $tag->id], $tag->status === 'in_stock' ? 'available' : 'inspection');

        return $tag;
    }

    /** Move an in-stock tag out of available stock (sale, write-off, return to supplier, dispatch). */
    public function tagOut(ProductTag $tag, string $newStatus, string $type, array $ref, ?string $bucketTo = null): void
    {
        $product = $tag->product ?? Product::findOrFail($tag->product_id);
        $delta = ['quantity' => '-1', 'gross_weight' => Dec::neg($tag->gross_weight), 'net_weight' => Dec::neg($tag->net_weight), 'fine_weight' => Dec::neg($tag->fine_weight), 'cost_amount' => Dec::neg($tag->cost_amount)];
        $wasAvailable = $tag->status === 'in_stock';
        $tag->forceFill(['status' => $newStatus, 'sold_at' => $newStatus === 'sold' ? now() : $tag->sold_at])->save();
        if ($wasAvailable) {
            $this->balance($product, (int) $tag->location_id, $delta);
        }
        $this->movement($product, (int) $tag->location_id, $type, $delta, $ref + ['product_tag_id' => $tag->id]);
        if ($bucketTo) {
            $this->movement($product, (int) $tag->location_id, $type, $this->negate($delta), $ref + ['product_tag_id' => $tag->id], $bucketTo);
        }
    }

    /** Bring a tag back into a location's available stock (receive transfer / inspection release). */
    public function tagIn(ProductTag $tag, int $locationId, string $type, array $ref, ?string $fromBucket = null, ?int $fromLocationId = null): void
    {
        $product = $tag->product ?? Product::findOrFail($tag->product_id);
        $delta = ['quantity' => '1', 'gross_weight' => $tag->gross_weight, 'net_weight' => $tag->net_weight, 'fine_weight' => $tag->fine_weight, 'cost_amount' => $tag->cost_amount];
        if ($fromBucket) {
            $this->movement($product, $fromLocationId ?? (int) $tag->location_id, $type, $this->negate($delta), $ref + ['product_tag_id' => $tag->id], $fromBucket);
        }
        // Location change is a controlled operation: bypass the "location immutable" model guard deliberately.
        ProductTag::withoutGlobalScopes()->whereKey($tag->id)->update(['location_id' => $locationId, 'status' => 'in_stock', 'sold_at' => null, 'updated_at' => now()]);
        $tag->refresh();
        $this->balance($product, $locationId, $delta);
        $this->movement($product, $locationId, $type, $delta, $ref + ['product_tag_id' => $tag->id]);
    }

    // ------------------------------------------------------------------ ledger & projection

    public function movement(Product $product, int $locationId, string $type, array $d, array $ref, string $bucket = 'available'): InventoryMovement
    {
        $m = new InventoryMovement();
        $m->forceFill([
            'location_id' => $locationId,
            'product_id' => $product->id,
            'product_tag_id' => $ref['product_tag_id'] ?? null,
            'stock_pool_id' => $ref['stock_pool_id'] ?? null,
            'metal_id' => $product->metal_id,
            'purity_id' => $product->purity_id,
            'movement_type' => $type,
            'stock_bucket' => $bucket,
            'quantity' => Dec::of($d['quantity']),
            'gross_weight' => Dec::weight($d['gross_weight']),
            'net_weight' => Dec::weight($d['net_weight']),
            'fine_weight' => Dec::weight($d['fine_weight']),
            'cost_amount' => Dec::money($d['cost_amount']),
            'reference_type' => $ref['reference_type'] ?? null,
            'reference_id' => $ref['reference_id'] ?? null,
            'notes' => $ref['notes'] ?? null,
            'created_by' => $this->ctx->userId(),
        ]);
        // Location writes may target a destination the user is not "at" (transfers) – checked by the caller.
        InventoryMovement::withoutEvents(fn () => $m->forceFill(['tenant_id' => $this->ctx->requireTenant()])->save());

        return $m;
    }

    /** Old-metal stock ledger entry (kept separate from sellable jewellery: bucket = old_metal). */
    public function oldMetalMovement(\App\Models\OldMetalBatch $b, string $type, int $sign, ?string $notes = null, ?string $refType = null, ?int $refId = null): void
    {
        $s = $sign < 0 ? '-1' : '1';
        $m = new InventoryMovement();
        $m->forceFill([
            'tenant_id' => $this->ctx->requireTenant(), 'location_id' => $b->location_id, 'old_metal_batch_id' => $b->id,
            'metal_id' => $b->metal_id, 'purity_id' => $b->purity_id, 'movement_type' => $type, 'stock_bucket' => 'old_metal',
            'quantity' => $s, 'gross_weight' => Dec::mul($b->gross_weight, $s), 'net_weight' => Dec::mul($b->recoverable_weight, $s),
            'fine_weight' => Dec::mul($b->fine_weight, $s), 'cost_amount' => Dec::money(Dec::mul($b->cost_amount, $s)),
            'reference_type' => $refType ?? 'old_metal_batch', 'reference_id' => $refId ?? $b->id, 'notes' => $notes,
            'created_by' => $this->ctx->userId(),
        ]);
        InventoryMovement::withoutEvents(fn () => $m->save());
    }

    public function balance(Product $product, int $locationId, array $d): void
    {
        // CHECK constraints are evaluated on the proposed INSERT row before ON CONFLICT, so outward
        // (negative) deltas must be a plain UPDATE of an existing row.
        if (Dec::isNeg($d['quantity']) || Dec::isNeg($d['net_weight'])) {
            try {
                $n = DB::update(
                    'UPDATE inventory_balances SET quantity = quantity + ?, gross_weight = gross_weight + ?, net_weight = net_weight + ?,
                        fine_weight = fine_weight + ?, cost_amount = cost_amount + ?, updated_at = now()
                     WHERE tenant_id = ? AND location_id = ? AND product_id = ?',
                    [Dec::of($d['quantity']), Dec::weight($d['gross_weight']), Dec::weight($d['net_weight']), Dec::weight($d['fine_weight']), Dec::money($d['cost_amount']),
                        $this->ctx->requireTenant(), $locationId, $product->id]
                );
            } catch (\Illuminate\Database\QueryException $e) {
                if (str_contains($e->getMessage(), 'non_negative')) {
                    throw ValidationException::withMessages(['stock' => "Insufficient stock for {$product->name}."]);
                }
                throw $e;
            }
            if ($n === 0) {
                throw ValidationException::withMessages(['stock' => "No stock of {$product->name} at this location."]);
            }

            return;
        }
        try {
            DB::statement(
                'INSERT INTO inventory_balances (tenant_id, location_id, product_id, metal_id, purity_id, category_id, quantity, gross_weight, net_weight, fine_weight, cost_amount, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, now(), now())
                 ON CONFLICT (tenant_id, location_id, product_id) DO UPDATE SET
                   quantity = inventory_balances.quantity + EXCLUDED.quantity,
                   gross_weight = inventory_balances.gross_weight + EXCLUDED.gross_weight,
                   net_weight = inventory_balances.net_weight + EXCLUDED.net_weight,
                   fine_weight = inventory_balances.fine_weight + EXCLUDED.fine_weight,
                   cost_amount = inventory_balances.cost_amount + EXCLUDED.cost_amount,
                   updated_at = now()',
                [$this->ctx->requireTenant(), $locationId, $product->id, $product->metal_id, $product->purity_id, $product->category_id,
                    Dec::of($d['quantity']), Dec::weight($d['gross_weight']), Dec::weight($d['net_weight']), Dec::weight($d['fine_weight']), Dec::money($d['cost_amount'])]
            );
        } catch (\Illuminate\Database\QueryException $e) {
            if (str_contains($e->getMessage(), 'non_negative')) {
                throw ValidationException::withMessages(['stock' => "Insufficient stock for {$product->name}."]);
            }
            throw $e;
        }
    }

    private function negate(array $d): array
    {
        return array_map(fn ($v) => Dec::neg($v), $d);
    }
}
