<?php

namespace App\Services\Inventory;

use App\Models\BusinessLocation;
use App\Models\Product;
use App\Models\ProductTag;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Models\User;
use App\Services\Access\AccessService;
use App\Services\Approvals\ApprovalService;
use App\Services\Audit\AuditService;
use App\Services\Pricing\PricingEngine;
use App\Services\Support\NumberService;
use App\Support\Decimal\Dec;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Draft → Requested → Approved → In transit → Completed  (Rejected / Cancelled).
 * Each stage is authorised against the location it acts on.
 */
class TransferService
{
    public function __construct(
        private TenantContext $ctx,
        private InventoryService $inventory,
        private AccessService $access,
        private NumberService $numbers,
        private AuditService $audit,
        private PricingEngine $engine,
    ) {}

    private function assertAt(User $user, int $locationId, string $perm): void
    {
        if (! in_array($locationId, $this->access->locationIds($user), true) || ! $this->access->has($user, $perm, $locationId)) {
            throw new AuthorizationException('You are not authorised for this step at this location.');
        }
    }

    private function lock(StockTransfer $t): StockTransfer
    {
        return StockTransfer::whereKey($t->id)->lockForUpdate()->firstOrFail();
    }

    public function create(array $input, User $user): StockTransfer
    {
        $from = $this->ctx->requireLocation();
        $this->assertAt($user, $from, 'inventory.transfer');
        $to = (int) $input['to_location_id'];
        if ($to === $from) {
            throw ValidationException::withMessages(['to_location_id' => 'Destination must be a different location.']);
        }
        BusinessLocation::where('is_active', true)->findOrFail($to); // same tenant via global scope

        return DB::transaction(function () use ($input, $user, $from, $to) {
            $t = StockTransfer::create([
                'transfer_number' => $this->numbers->next('transfer', $from), 'from_location_id' => $from, 'to_location_id' => $to,
                'status' => 'draft', 'notes' => $input['notes'] ?? null, 'created_by' => $user->id,
            ]);
            $seen = [];
            foreach ($input['items'] as $i => $it) {
                if (! empty($it['product_tag_id'])) {
                    $tag = ProductTag::where('location_id', $from)->where('status', 'in_stock')->find($it['product_tag_id']);
                    if (! $tag || isset($seen[$tag->id])) {
                        throw ValidationException::withMessages(["items.{$i}.product_tag_id" => 'Tag not available at the source location.']);
                    }
                    $seen[$tag->id] = true;
                    StockTransferItem::create(['stock_transfer_id' => $t->id, 'product_id' => $tag->product_id, 'product_tag_id' => $tag->id,
                        'quantity' => '1', 'gross_weight' => $tag->gross_weight, 'net_weight' => $tag->net_weight, 'fine_weight' => $tag->fine_weight, 'cost_amount' => $tag->cost_amount]);
                } else {
                    $p = Product::with('purity')->findOrFail($it['product_id']);
                    if ($p->stock_type !== 'bulk') {
                        throw ValidationException::withMessages(["items.{$i}.product_id" => 'Select tags for tagged products.']);
                    }
                    $w = $this->engine->weights($it['gross_weight'] ?? $it['net_weight'], '0', Dec::sub($it['gross_weight'] ?? $it['net_weight'], $it['net_weight']), $p->purity->fineness);
                    StockTransferItem::create(['stock_transfer_id' => $t->id, 'product_id' => $p->id, 'quantity' => $it['quantity'] ?? '1',
                        'gross_weight' => $w['gross_weight'], 'net_weight' => $w['net_weight'], 'fine_weight' => $w['fine_weight'], 'cost_amount' => '0']);
                }
            }
            $this->audit->log('transfer.created', $t);
            if (! empty($input['submit'])) {
                $this->submit($t, $user, $input['reason'] ?? null);
            }

            return $t->fresh(['items']);
        });
    }

    public function submit(StockTransfer $t, User $user, ?string $reason = null): StockTransfer
    {
        return DB::transaction(function () use ($t, $user, $reason) {
            $t = $this->lock($t);
            $this->assertAt($user, (int) $t->from_location_id, 'inventory.transfer');
            if ($t->status !== 'draft') {
                throw ValidationException::withMessages(['status' => 'Only drafts can be submitted.']);
            }
            $t->forceFill(['status' => 'requested', 'requested_by' => $user->id, 'requested_at' => now()])->save();
            app(ApprovalService::class)->request('stock_transfer', "Transfer {$t->transfer_number} to ".BusinessLocation::find($t->to_location_id)?->name,
                $reason ?: ($t->notes ?: 'Stock transfer request'), ['transfer_id' => $t->id], $t, null, (int) $t->from_location_id);
            $this->audit->log('transfer.requested', $t);

            return $t;
        });
    }

    /** Approval handler. */
    public function approve(StockTransfer $t, User $approver): void
    {
        $t = $this->lock($t);
        if ($t->status !== 'requested') {
            throw ValidationException::withMessages(['status' => 'Transfer is not awaiting approval.']);
        }
        $t->forceFill(['status' => 'approved', 'approved_by' => $approver->id, 'approved_at' => now()])->save();
    }

    public function reject(StockTransfer $t, User $approver, ?string $note): void
    {
        $t = $this->lock($t);
        $t->forceFill(['status' => 'rejected', 'rejected_by' => $approver->id, 'rejected_at' => now(), 'rejection_reason' => $note])->save();
    }

    public function dispatch(StockTransfer $t, User $user): StockTransfer
    {
        return DB::transaction(function () use ($t, $user) {
            $t = $this->lock($t);
            $this->assertAt($user, (int) $t->from_location_id, 'inventory.transfer');
            if ($t->status !== 'approved') {
                throw ValidationException::withMessages(['status' => 'Transfer must be approved before dispatch.']);
            }
            $ref = ['reference_type' => 'stock_transfer', 'reference_id' => $t->id];
            foreach (StockTransferItem::where('stock_transfer_id', $t->id)->get() as $it) {
                $product = Product::findOrFail($it->product_id);
                if ($it->product_tag_id) {
                    $tag = $this->inventory->lockAvailableTag((int) $it->product_tag_id, (int) $t->from_location_id);
                    $this->inventory->tagOut($tag, 'in_transit', 'transfer_out', $ref, 'in_transit');
                } else {
                    $r = $this->inventory->takeFromPool($product, (int) $t->from_location_id, $it->only(['quantity', 'gross_weight', 'net_weight', 'fine_weight']), 'transfer_out', $ref);
                    $it->forceFill(['cost_amount' => $r['cost_amount']])->save();
                    $this->inventory->movement($product, (int) $t->from_location_id, 'transfer_out',
                        ['quantity' => $it->quantity, 'gross_weight' => $it->gross_weight, 'net_weight' => $it->net_weight, 'fine_weight' => $it->fine_weight, 'cost_amount' => $r['cost_amount']],
                        $ref, 'in_transit');
                }
            }
            $t->forceFill(['status' => 'in_transit', 'dispatched_by' => $user->id, 'dispatched_at' => now()])->save();
            $this->audit->log('transfer.dispatched', $t);

            return $t;
        });
    }

    public function receive(StockTransfer $t, User $user): StockTransfer
    {
        return DB::transaction(function () use ($t, $user) {
            $t = $this->lock($t);
            $this->assertAt($user, (int) $t->to_location_id, 'inventory.transfer');
            if ($t->status !== 'in_transit') {
                throw ValidationException::withMessages(['status' => 'Transfer is not in transit.']);
            }
            $this->landAt($t, (int) $t->to_location_id, 'transfer_in');
            $t->forceFill(['status' => 'completed', 'received_by' => $user->id, 'received_at' => now()])->save();
            $this->audit->log('transfer.received', $t);

            return $t;
        });
    }

    /** Move in-transit stock to $locationId (destination on receive, source on cancellation). */
    private function landAt(StockTransfer $t, int $locationId, string $type): void
    {
        $ref = ['reference_type' => 'stock_transfer', 'reference_id' => $t->id];
        foreach (StockTransferItem::where('stock_transfer_id', $t->id)->get() as $it) {
            $product = Product::findOrFail($it->product_id);
            $d = ['quantity' => $it->quantity, 'gross_weight' => $it->gross_weight, 'net_weight' => $it->net_weight, 'fine_weight' => $it->fine_weight, 'cost_amount' => $it->cost_amount];
            if ($it->product_tag_id) {
                $tag = ProductTag::withoutGlobalScope('location')->whereKey($it->product_tag_id)->lockForUpdate()->firstOrFail();
                if ($tag->status !== 'in_transit') {
                    throw ValidationException::withMessages(['status' => "Tag {$tag->tag_number} is not in transit."]);
                }
                $this->inventory->tagIn($tag, $locationId, $type, $ref, 'in_transit', (int) $t->from_location_id);
            } else {
                $this->inventory->movement($product, (int) $t->from_location_id, $type, array_map(fn ($v) => Dec::neg($v), $d), $ref, 'in_transit');
                $this->inventory->addToPool($product, $locationId, $d, $it->cost_amount, $type, $ref);
            }
        }
    }

    public function cancel(StockTransfer $t, User $user, string $reason): StockTransfer
    {
        return DB::transaction(function () use ($t, $user, $reason) {
            $t = $this->lock($t);
            $this->assertAt($user, (int) $t->from_location_id, 'inventory.transfer');
            if (! in_array($t->status, ['draft', 'requested', 'approved', 'in_transit'], true)) {
                throw ValidationException::withMessages(['status' => 'This transfer can no longer be cancelled.']);
            }
            if ($t->status === 'in_transit') {
                // Controlled cancellation: goods come back to source.
                $this->landAt($t, (int) $t->from_location_id, 'transfer_in');
            }
            if ($t->status === 'requested') {
                \App\Models\ApprovalRequest::where('subject_type', 'StockTransfer')->where('subject_id', $t->id)->where('status', 'pending')->update(['status' => 'cancelled']);
            }
            $t->forceFill(['status' => 'cancelled', 'cancelled_by' => $user->id, 'cancelled_at' => now(), 'rejection_reason' => $reason])->save();
            $this->audit->log('transfer.cancelled', $t, null, null, $reason);

            return $t;
        });
    }
}
