<?php

namespace App\Services\Sales;

use App\Models\Product;
use App\Models\ProductTag;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleReturn;
use App\Models\SaleReturnItem;
use App\Models\User;
use App\Services\Access\AccessService;
use App\Services\Approvals\ApprovalService;
use App\Services\Audit\AuditService;
use App\Services\Finance\JournalService;
use App\Services\Finance\LedgerService;
use App\Services\Finance\PaymentService;
use App\Services\Inventory\InventoryService;
use App\Services\Support\NumberService;
use App\Support\Decimal\Dec;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Returns always reference the original invoice snapshot: amounts are pro-rated from the
 * original line (never re-priced at today's rate).
 */
class SaleReturnService
{
    public function __construct(
        private TenantContext $ctx,
        private InventoryService $inventory,
        private LedgerService $ledger,
        private JournalService $journal,
        private PaymentService $payments,
        private NumberService $numbers,
        private AuditService $audit,
        private AccessService $access,
    ) {}

    /** Either executes immediately (has sales.refund for refunds) or raises an approval request. */
    public function requestOrCreate(Sale $sale, array $input, User $user): array
    {
        $needsApproval = $input['settlement'] === 'refund' && ! $this->access->has($user, 'sales.refund');
        $preview = $this->calculate($sale, $input['items']);
        if ($needsApproval && ! empty($input['approval_id'])) {
            return DB::transaction(function () use ($sale, $input, $preview) {
                app(ApprovalService::class)->consumeToken((int) $input['approval_id'], 'refund', '0', $sale,
                    fn ($r) => (int) ($r->payload['sale_id'] ?? 0) === $sale->id && \App\Support\Decimal\Dec::lte($preview['total'], $r->amount ?? '0'));

                return ['status' => 'completed', 'return' => $this->create($sale, $input)];
            });
        }
        if ($needsApproval) {
            $req = app(ApprovalService::class)->request('refund', "Refund ₹{$preview['total']} on {$sale->invoice_number}", $input['reason'],
                ['sale_id' => $sale->id, 'input' => $input], $sale, $preview['total']);

            return ['status' => 'pending', 'approval' => $req];
        }

        return ['status' => 'completed', 'return' => $this->create($sale, $input)];
    }

    /** Pro-rated amounts for requested return lines (validates remaining qty / weight). */
    public function calculate(Sale $sale, array $items): array
    {
        if (! in_array($sale->status, ['finalized', 'partially_returned'], true)) {
            throw ValidationException::withMessages(['sale' => 'This invoice cannot be returned.']);
        }
        $lines = [];
        $sum = ['taxable' => '0', 'cgst' => '0', 'sgst' => '0', 'igst' => '0', 'tax' => '0', 'total' => '0', 'cost' => '0'];
        foreach ($items as $i => $r) {
            /** @var SaleItem $si */
            $si = SaleItem::where('sale_id', $sale->id)->findOrFail($r['sale_item_id']);
            $remainingNet = Dec::sub($si->net_weight, $si->returned_net_weight);
            $remainingQty = Dec::sub($si->quantity, $si->returned_quantity);
            if ($si->product_tag_id) {
                if (! Dec::isZero($si->returned_quantity)) {
                    throw ValidationException::withMessages(["items.{$i}" => "{$si->item_name} was already returned."]);
                }
                $net = $si->net_weight;
                $qty = $si->quantity;
            } else {
                $net = Dec::weight($r['net_weight'] ?? $remainingNet);
                $qty = Dec::of($r['quantity'] ?? $remainingQty);
                if (! Dec::gt($net, '0') || Dec::gt($net, $remainingNet) || Dec::gt($qty, $remainingQty) || Dec::isNeg($qty)) {
                    throw ValidationException::withMessages(["items.{$i}.net_weight" => "Return for {$si->item_name} must be between 0 and {$remainingNet} g / {$remainingQty} pcs."]);
                }
            }
            $ratio = Dec::isZero($si->net_weight) ? Dec::div($qty, $si->quantity) : Dec::div($net, $si->net_weight);
            $full = Dec::cmp($net, $remainingNet) === 0 && Dec::cmp($qty, $remainingQty) === 0;
            $part = function (string $col) use ($si, $ratio, $full) {
                if ($full) {
                    // Last return takes any rounding remainder so totals reconcile exactly.
                    $already = SaleReturnItem::where('sale_item_id', $si->id)->sum($col === 'cost_amount' ? 'cost_amount' : $col);

                    return Dec::money(Dec::sub($si->{$col}, (string) $already));
                }

                return Dec::money(Dec::mul($si->{$col}, $ratio));
            };
            $l = [
                'sale_item' => $si, 'quantity' => $qty, 'net_weight' => $net,
                'gross_weight' => Dec::weight(Dec::mul($si->gross_weight, $ratio)),
                'fine_weight' => Dec::weight(Dec::mul($si->fine_weight, $ratio)),
                'taxable_amount' => $part('taxable_amount'), 'cgst_amount' => $part('cgst_amount'),
                'sgst_amount' => $part('sgst_amount'), 'igst_amount' => $part('igst_amount'),
                'cost_amount' => $part('cost_amount'), 'tax_rate' => $si->tax_rate,
            ];
            $l['tax_amount'] = Dec::money(Dec::add($l['cgst_amount'], $l['sgst_amount'], $l['igst_amount']));
            $l['total_amount'] = Dec::money(Dec::add($l['taxable_amount'], $l['tax_amount']));
            foreach (['taxable' => 'taxable_amount', 'cgst' => 'cgst_amount', 'sgst' => 'sgst_amount', 'igst' => 'igst_amount', 'tax' => 'tax_amount', 'total' => 'total_amount', 'cost' => 'cost_amount'] as $k => $c) {
                $sum[$k] = Dec::money(Dec::add($sum[$k], $l[$c]));
            }
            $lines[] = $l;
        }
        if (! $lines) {
            throw ValidationException::withMessages(['items' => 'Select items to return.']);
        }

        return $sum + ['lines' => $lines];
    }

    public function create(Sale $sale, array $input): SaleReturn
    {
        return DB::transaction(function () use ($sale, $input) {
            $sale = Sale::whereKey($sale->id)->lockForUpdate()->firstOrFail();
            SaleItem::where('sale_id', $sale->id)->lockForUpdate()->get();
            $c = $this->calculate($sale, $input['items']);
            $settlement = $input['settlement'];
            if ($settlement === 'adjust_due' && Dec::gt($c['total'], $sale->balance_due)) {
                throw ValidationException::withMessages(['settlement' => "Only ₹{$sale->balance_due} is due – choose refund or credit note."]);
            }
            $walkIn = (bool) \App\Models\Customer::whereKey($sale->customer_id)->value('is_walk_in');
            if ($settlement === 'credit_note' && $walkIn) {
                throw ValidationException::withMessages(['settlement' => 'Credit note needs a registered customer. Choose refund.']);
            }

            $ret = SaleReturn::create([
                'location_id' => $sale->location_id, 'return_number' => $this->numbers->next('credit_note'),
                'sale_id' => $sale->id, 'customer_id' => $sale->customer_id, 'reason' => $input['reason'],
                'settlement' => $settlement, 'taxable_amount' => $c['taxable'], 'tax_rate' => '0',
                'cgst_amount' => $c['cgst'], 'sgst_amount' => $c['sgst'], 'igst_amount' => $c['igst'],
                'tax_amount' => $c['tax'], 'total_amount' => $c['total'], 'cost_amount' => $c['cost'],
                'created_by' => $this->ctx->userId(),
            ]);
            $ref = ['reference_type' => 'sale_return', 'reference_id' => $ret->id];
            foreach ($c['lines'] as $l) {
                $si = $l['sale_item'];
                SaleReturnItem::create([
                    'sale_return_id' => $ret->id, 'sale_item_id' => $si->id, 'quantity' => $l['quantity'],
                    'gross_weight' => $l['gross_weight'], 'net_weight' => $l['net_weight'], 'fine_weight' => $l['fine_weight'],
                    'taxable_amount' => $l['taxable_amount'], 'tax_rate' => $l['tax_rate'], 'cgst_amount' => $l['cgst_amount'],
                    'sgst_amount' => $l['sgst_amount'], 'igst_amount' => $l['igst_amount'], 'tax_amount' => $l['tax_amount'],
                    'total_amount' => $l['total_amount'], 'cost_amount' => $l['cost_amount'], 'inspection_status' => 'pending',
                ]);
                $si->forceFill([
                    'returned_quantity' => Dec::add($si->returned_quantity, $l['quantity']),
                    'returned_net_weight' => Dec::weight(Dec::add($si->returned_net_weight, $l['net_weight'])),
                ])->save();
                // Returned goods go to inspection – not sellable until released.
                $product = Product::findOrFail($si->product_id);
                $delta = ['quantity' => $l['quantity'], 'gross_weight' => $l['gross_weight'], 'net_weight' => $l['net_weight'], 'fine_weight' => $l['fine_weight'], 'cost_amount' => $l['cost_amount']];
                if ($si->product_tag_id) {
                    ProductTag::whereKey($si->product_tag_id)->lockForUpdate()->firstOrFail()->forceFill(['status' => 'pending_inspection'])->save();
                    $ref['product_tag_id'] = $si->product_tag_id;
                }
                $this->inventory->movement($product, (int) $sale->location_id, 'sale_return', $delta, $ref, 'inspection');
                unset($ref['product_tag_id']);
            }

            // Money
            $settleAccount = '2100';
            if ($settlement === 'refund') {
                $method = $input['refund_method'] ?? 'cash';
                $p = $this->payments->record([
                    'direction' => 'out', 'purpose' => 'refund', 'method' => $method, 'amount' => $c['total'],
                    'reference_no' => $input['reference_no'] ?? null, 'customer_id' => $sale->customer_id,
                    'reference_type' => 'sale_return', 'reference_id' => $ret->id, 'notes' => "Refund {$ret->return_number}",
                ]);
                $settleAccount = JournalService::METHOD_ACCOUNT[$method];
                $this->ledger->customer((int) $sale->customer_id, 'credit_note', '0', $c['total'], 'sale_return', $ret->id, "Credit note {$ret->return_number}");
                $this->ledger->customer((int) $sale->customer_id, 'refund', $c['total'], '0', 'payment', $p->id, 'Refund paid');
            } elseif ($settlement === 'credit_note') {
                $this->ledger->customerAdvance((int) $sale->customer_id, $c['total'], 'sale_return', $ret->id, "Credit note {$ret->return_number}");
            } else {
                $settleAccount = '1100';
                $this->ledger->customer((int) $sale->customer_id, 'credit_note', '0', $c['total'], 'sale_return', $ret->id, "Credit note {$ret->return_number} adjusted to due");
                $sale->forceFill(['balance_due' => Dec::money(Dec::sub($sale->balance_due, $c['total']))]);
            }

            $this->journal->post("Sales return {$ret->return_number}", 'sale_return', $ret->id, [
                ['4100', $c['taxable'], '0', 'Sales return'],
                ['2201', $c['cgst'], '0'], ['2202', $c['sgst'], '0'], ['2203', $c['igst'], '0'],
                [$settleAccount, '0', $c['total']],
                ['1200', $c['cost'], '0', 'Returned stock (inspection)'], ['5000', '0', $c['cost']],
            ], (int) $sale->location_id);

            $fullyReturned = SaleItem::where('sale_id', $sale->id)->get()->every(fn ($i) => Dec::cmp($i->returned_net_weight, $i->net_weight) === 0 && Dec::cmp($i->returned_quantity, $i->quantity) === 0);
            $sale->forceFill([
                'returned_amount' => Dec::money(Dec::add($sale->returned_amount, $c['total'])),
                'status' => $fullyReturned ? 'returned' : 'partially_returned',
            ])->save();
            $this->audit->log('sale.returned', $ret, null, ['sale' => $sale->invoice_number, 'total' => $c['total'], 'settlement' => $settlement], $input['reason']);

            return $ret->load('items');
        });
    }

    /** Inspection: release to sellable stock or mark damaged. */
    public function inspect(SaleReturnItem $item, string $result, ?string $notes): SaleReturnItem
    {
        return DB::transaction(function () use ($item, $result, $notes) {
            $item = SaleReturnItem::whereKey($item->id)->lockForUpdate()->firstOrFail();
            if ($item->inspection_status !== 'pending') {
                throw ValidationException::withMessages(['inspection' => 'Already inspected.']);
            }
            $ret = SaleReturn::findOrFail($item->sale_return_id);
            $si = SaleItem::findOrFail($item->sale_item_id);
            $product = Product::findOrFail($si->product_id);
            $ref = ['reference_type' => 'sale_return', 'reference_id' => $ret->id, 'notes' => $notes];
            $delta = ['quantity' => $item->quantity, 'gross_weight' => $item->gross_weight, 'net_weight' => $item->net_weight, 'fine_weight' => $item->fine_weight, 'cost_amount' => $item->cost_amount];
            $neg = array_map(fn ($v) => Dec::neg($v), $delta);

            if ($result === 'sellable') {
                if ($si->product_tag_id) {
                    $tag = ProductTag::whereKey($si->product_tag_id)->lockForUpdate()->firstOrFail();
                    $this->inventory->tagIn($tag, (int) $ret->location_id, 'inspection_release', $ref, 'inspection');
                } else {
                    $this->inventory->movement($product, (int) $ret->location_id, 'inspection_release', $neg, $ref, 'inspection');
                    $this->inventory->addToPool($product, (int) $ret->location_id, $delta, $item->cost_amount, 'inspection_release', $ref);
                }
            } else {
                $this->inventory->movement($product, (int) $ret->location_id, 'damage', $neg, $ref, 'inspection');
                $this->inventory->movement($product, (int) $ret->location_id, 'damage', $delta, $ref + ['product_tag_id' => $si->product_tag_id], 'damaged');
                if ($si->product_tag_id) {
                    ProductTag::whereKey($si->product_tag_id)->update(['status' => 'damaged']);
                }
            }
            $item->forceFill(['inspection_status' => $result])->save();
            $this->audit->log('sale_return.inspected', $ret, null, ['item' => $item->id, 'result' => $result], $notes);

            return $item;
        });
    }
}
