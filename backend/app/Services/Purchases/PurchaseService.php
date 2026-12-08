<?php

namespace App\Services\Purchases;

use App\Models\BusinessLocation;
use App\Models\Product;
use App\Models\ProductTag;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnItem;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Access\AccessService;
use App\Services\Approvals\ApprovalService;
use App\Services\Audit\AuditService;
use App\Services\Finance\JournalService;
use App\Services\Finance\LedgerService;
use App\Services\Finance\PaymentService;
use App\Services\Inventory\InventoryService;
use App\Services\Pricing\PricingEngine;
use App\Services\Support\NumberService;
use App\Support\Decimal\Dec;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PurchaseService
{
    public function __construct(
        private TenantContext $ctx,
        private PricingEngine $engine,
        private InventoryService $inventory,
        private LedgerService $ledger,
        private JournalService $journal,
        private PaymentService $payments,
        private NumberService $numbers,
        private AuditService $audit,
        private AccessService $access,
    ) {}

    private function intra(Supplier $s): bool
    {
        $loc = BusinessLocation::findOrFail($this->ctx->requireLocation());
        $a = $loc->state_code ?: ($loc->gstin ? substr($loc->gstin, 0, 2) : null);
        $b = $s->state_code ?: ($s->gstin ? substr($s->gstin, 0, 2) : null);

        return ! $a || ! $b || $a === $b;
    }

    /** Calculate lines and totals (used for preview and save). */
    public function calculate(array $input): array
    {
        $supplier = Supplier::findOrFail($input['supplier_id']);
        $intra = $this->intra($supplier);
        $lines = [];
        $tags = [];
        foreach ($input['items'] ?? [] as $i => $it) {
            $product = Product::with('purity', 'taxRate')->findOrFail($it['product_id']);
            if ($product->stock_type === 'tagged') {
                if (empty($it['tag_number'])) {
                    throw ValidationException::withMessages(["items.{$i}.tag_number" => 'Tag number is required for tagged items.']);
                }
                if (isset($tags[$it['tag_number']]) || ProductTag::where('tag_number', $it['tag_number'])->exists()) {
                    throw ValidationException::withMessages(["items.{$i}.tag_number" => "Tag {$it['tag_number']} already exists."]);
                }
                $tags[$it['tag_number']] = true;
                $it['quantity'] = '1';
            }
            $calc = $this->engine->purchaseLine([
                'gross_weight' => $it['gross_weight'], 'stone_weight' => $it['stone_weight'] ?? '0', 'other_weight' => $it['other_weight'] ?? '0',
                'fineness' => $product->purity->fineness, 'rate_basis' => $it['rate_basis'] ?? 'purity', 'rate' => $it['rate'],
                'va_weight' => $it['va_weight'] ?? '0', 'making_amount' => $it['making_amount'] ?? '0', 'stone_charge' => $it['stone_charge'] ?? '0',
                'tax_rate' => $it['tax_rate'] ?? ($product->taxRate?->rate ?? '3'), 'intra_state' => $intra, 'quantity' => $it['quantity'] ?? '1',
            ]);
            if (! Dec::gt($calc['net_weight'], '0')) {
                throw ValidationException::withMessages(["items.{$i}.gross_weight" => 'Enter the weight.']);
            }
            $lines[] = ['product' => $product, 'input' => $it, 'calc' => $calc];
        }
        if (! $lines) {
            throw ValidationException::withMessages(['items' => 'Add at least one item.']);
        }
        $sum = fn ($k) => array_reduce($lines, fn ($c, $l) => Dec::add($c, $l['calc'][$k]), '0');
        $other = Dec::money($input['other_expenses'] ?? '0');
        $taxable = Dec::money($sum('taxable_amount'));
        $tax = Dec::money($sum('tax_amount'));
        $raw = Dec::add($taxable, $tax, $other);
        $total = Dec::roundTo($raw, '1');

        // Allocate other expenses (freight, hallmarking) to item cost in proportion to taxable value.
        $remaining = $other;
        foreach ($lines as $idx => &$l) {
            $share = $idx === array_key_last($lines) ? $remaining : (Dec::isZero($taxable) ? '0' : Dec::money(Dec::mul($other, Dec::div($l['calc']['taxable_amount'], $taxable))));
            $remaining = Dec::sub($remaining, $share);
            $l['calc']['cost_amount'] = Dec::money(Dec::add($l['calc']['cost_amount'], $share));
        }
        unset($l);

        return [
            'intra_state' => $intra, 'lines' => $lines,
            'totals' => [
                'metal_value' => Dec::money($sum('metal_value')), 'making_amount' => Dec::money(Dec::add($sum('making_amount'), $sum('va_amount'), $sum('stone_charge'))),
                'other_expenses' => $other, 'taxable_amount' => $taxable,
                'cgst_amount' => Dec::money($sum('cgst_amount')), 'sgst_amount' => Dec::money($sum('sgst_amount')), 'igst_amount' => Dec::money($sum('igst_amount')),
                'tax_amount' => $tax, 'round_off' => Dec::money(Dec::sub($total, $raw)), 'total_amount' => $total,
                'total_net_weight' => Dec::weight($sum('net_weight')), 'total_fine_weight' => Dec::weight($sum('fine_weight')),
            ],
        ];
    }

    /** Save as draft / ordered, or finalise (stock inward) – approval may be required. */
    public function save(array $input, User $user, ?Purchase $existing = null): Purchase
    {
        return DB::transaction(function () use ($input, $user, $existing) {
            $c = $this->calculate($input);
            $action = $input['action'] ?? 'draft'; // draft | order | finalize
            if ($existing && ! in_array($existing->status, ['draft', 'ordered'], true)) {
                throw ValidationException::withMessages(['status' => 'Only draft or ordered purchases can be edited.']);
            }
            $data = array_merge($c['totals'], [
                'supplier_id' => $input['supplier_id'], 'supplier_invoice_no' => $input['supplier_invoice_no'] ?? null,
                'supplier_invoice_date' => $input['supplier_invoice_date'] ?? null, 'intra_state' => $c['intra_state'],
                'notes' => $input['notes'] ?? null, 'purchase_date' => $input['purchase_date'] ?? now('Asia/Kolkata')->toDateString(),
                'status' => $action === 'order' ? 'ordered' : 'draft', 'balance_amount' => $c['totals']['total_amount'],
            ]);
            unset($data['total_net_weight'], $data['total_fine_weight']);
            if ($existing) {
                $p = Purchase::whereKey($existing->id)->lockForUpdate()->firstOrFail();
                $p->forceFill($data)->save();
                PurchaseItem::where('purchase_id', $p->id)->delete();
            } else {
                $p = Purchase::create($data + ['created_by' => $user->id]);
            }
            foreach ($c['lines'] as $l) {
                $x = $l['calc'];
                PurchaseItem::create([
                    'purchase_id' => $p->id, 'product_id' => $l['product']->id, 'metal_id' => $l['product']->metal_id,
                    'purity_id' => $l['product']->purity_id, 'tag_number' => $l['input']['tag_number'] ?? null, 'huid' => $l['input']['huid'] ?? null,
                    'quantity' => $x['quantity'], 'gross_weight' => $x['gross_weight'], 'stone_weight' => $x['stone_weight'],
                    'other_weight' => $x['other_weight'], 'net_weight' => $x['net_weight'], 'fine_weight' => $x['fine_weight'],
                    'rate_basis' => $x['rate_basis'], 'rate' => $x['rate'], 'va_weight' => $x['va_weight'], 'va_amount' => $x['va_amount'],
                    'metal_value' => $x['metal_value'], 'making_amount' => $x['making_amount'], 'stone_charge' => $x['stone_charge'],
                    'taxable_amount' => $x['taxable_amount'], 'tax_rate' => $x['tax_rate'], 'cgst_amount' => $x['cgst_amount'],
                    'sgst_amount' => $x['sgst_amount'], 'igst_amount' => $x['igst_amount'], 'tax_amount' => $x['tax_amount'],
                    'line_total' => $x['line_total'], 'cost_amount' => $x['cost_amount'],
                ]);
            }
            $this->audit->log($existing ? 'purchase.updated' : 'purchase.created', $p, null, ['total' => $p->total_amount, 'status' => $p->status]);

            if ($action === 'finalize') {
                if ($this->access->has($user, 'purchases.approve')) {
                    $this->finalize($p, $user, $input['payments'] ?? []);
                } else {
                    $p->forceFill(['status' => 'pending_approval'])->save();
                    app(ApprovalService::class)->request('purchase', "Purchase from {$p->supplier?->name} – ₹{$p->total_amount}",
                        $input['reason'] ?? 'Please approve this purchase for stock inward.', ['purchase_id' => $p->id, 'payments' => $input['payments'] ?? []], $p, $p->total_amount);
                }
            }

            return $p->fresh(['items', 'supplier']);
        });
    }

    /** Stock inward + supplier ledger + journal. */
    public function finalize(Purchase $p, User $approver, array $tenders = []): Purchase
    {
        $p = Purchase::whereKey($p->id)->lockForUpdate()->firstOrFail();
        if (! in_array($p->status, ['draft', 'ordered', 'pending_approval'], true)) {
            throw ValidationException::withMessages(['status' => 'Purchase is already finalised or cancelled.']);
        }
        $p->forceFill(['status' => 'finalized', 'purchase_number' => $this->numbers->next('purchase', (int) $p->location_id), 'finalized_at' => now(), 'approved_by' => $approver->id])->save();
        $ref = ['reference_type' => 'purchase', 'reference_id' => $p->id];
        foreach (PurchaseItem::where('purchase_id', $p->id)->get() as $it) {
            $product = Product::findOrFail($it->product_id);
            if ($product->stock_type === 'tagged') {
                $tag = $this->inventory->createTag($product, (int) $p->location_id, [
                    'tag_number' => $it->tag_number, 'barcode' => $it->tag_number, 'huid' => $it->huid,
                    'gross_weight' => $it->gross_weight, 'stone_weight' => $it->stone_weight, 'other_weight' => $it->other_weight,
                    'net_weight' => $it->net_weight, 'fine_weight' => $it->fine_weight, 'cost_amount' => $it->cost_amount,
                    'stone_charge' => '0', 'purchase_item_id' => $it->id,
                ], 'purchase_in', $ref);
                $it->forceFill(['product_tag_id' => $tag->id])->save();
            } else {
                $this->inventory->addToPool($product, (int) $p->location_id, $it->only(['quantity', 'gross_weight', 'net_weight', 'fine_weight']), $it->cost_amount, 'purchase_in', $ref);
            }
        }
        $this->ledger->supplier((int) $p->supplier_id, 'purchase', '0', $p->total_amount, 'purchase', $p->id, "Purchase {$p->purchase_number}".($p->supplier_invoice_no ? " / {$p->supplier_invoice_no}" : ''));
        $inventoryValue = Dec::money(Dec::add($p->taxable_amount, $p->other_expenses));
        $this->journal->post("Purchase {$p->purchase_number}", 'purchase', $p->id, [
            ['1200', $inventoryValue, '0', 'Stock inward'],
            ['1300', $p->tax_amount, '0', 'Input GST'],
            ['4900', $p->round_off, '0', 'Round off'],
            ['2000', '0', $p->total_amount, 'Supplier payable'],
        ], (int) $p->location_id);
        if ($tenders) {
            $this->pay($p, $tenders);
        }
        $this->audit->log('purchase.finalized', $p, null, ['number' => $p->purchase_number, 'total' => $p->total_amount]);

        return $p;
    }

    public function pay(Purchase $p, array $tenders): Purchase
    {
        $p = Purchase::whereKey($p->id)->lockForUpdate()->firstOrFail();
        $amount = $this->payments->validateTenders($tenders);
        if (Dec::gt($amount, $p->balance_amount)) {
            throw ValidationException::withMessages(['payments' => "Only ₹{$p->balance_amount} is payable on this purchase."]);
        }
        foreach ($tenders as $t) {
            $pay = $this->payments->record([
                'direction' => 'out', 'purpose' => 'purchase', 'method' => $t['method'], 'amount' => $t['amount'],
                'reference_no' => $t['reference_no'] ?? null, 'supplier_id' => $p->supplier_id,
                'reference_type' => 'purchase', 'reference_id' => $p->id, 'allocate_to' => ['purchase', $p->id],
            ]);
            $this->ledger->supplier((int) $p->supplier_id, 'payment', $pay->amount, '0', 'payment', $pay->id, strtoupper($pay->method)." paid – {$p->purchase_number}");
            $this->journal->post("Payment for {$p->purchase_number}", 'payment', $pay->id, [
                ['2000', $pay->amount, '0'], [JournalService::METHOD_ACCOUNT[$pay->method], '0', $pay->amount],
            ]);
        }
        $p->forceFill(['paid_amount' => Dec::money(Dec::add($p->paid_amount, $amount)), 'balance_amount' => Dec::money(Dec::sub($p->balance_amount, $amount))])->save();

        return $p;
    }

    public function cancel(Purchase $p): Purchase
    {
        if (! in_array($p->status, ['draft', 'ordered', 'pending_approval'], true)) {
            throw ValidationException::withMessages(['status' => 'Finalised purchases must be reversed with a purchase return.']);
        }
        $p->forceFill(['status' => 'cancelled'])->save();
        $this->audit->log('purchase.cancelled', $p);

        return $p;
    }

    /** Purchase return: stock out at original cost, supplier debit note. */
    public function createReturn(Purchase $p, array $items, string $reason): PurchaseReturn
    {
        return DB::transaction(function () use ($p, $items, $reason) {
            $p = Purchase::whereKey($p->id)->lockForUpdate()->firstOrFail();
            if ($p->status !== 'finalized') {
                throw ValidationException::withMessages(['status' => 'Only finalised purchases can be returned.']);
            }
            $ret = PurchaseReturn::create([
                'location_id' => $p->location_id, 'return_number' => $this->numbers->next('purchase_return', (int) $p->location_id),
                'purchase_id' => $p->id, 'supplier_id' => $p->supplier_id, 'reason' => $reason, 'created_by' => $this->ctx->userId(),
            ]);
            $sum = ['taxable_amount' => '0', 'cgst_amount' => '0', 'sgst_amount' => '0', 'igst_amount' => '0', 'tax_amount' => '0', 'total_amount' => '0', 'cost_amount' => '0'];
            $ref = ['reference_type' => 'purchase_return', 'reference_id' => $ret->id];
            foreach ($items as $i => $r) {
                $it = PurchaseItem::where('purchase_id', $p->id)->lockForUpdate()->findOrFail($r['purchase_item_id']);
                $product = Product::findOrFail($it->product_id);
                $remNet = Dec::sub($it->net_weight, $it->returned_net_weight);
                $net = $it->product_tag_id ? $it->net_weight : Dec::weight($r['net_weight'] ?? $remNet);
                $qty = $it->product_tag_id ? '1' : Dec::of($r['quantity'] ?? Dec::sub($it->quantity, $it->returned_quantity));
                if (! Dec::gt($net, '0') || Dec::gt($net, $remNet)) {
                    throw ValidationException::withMessages(["items.{$i}.net_weight" => "Return weight must be up to {$remNet} g."]);
                }
                $ratio = Dec::div($net, $it->net_weight);
                $row = [];
                foreach (['taxable_amount', 'cgst_amount', 'sgst_amount', 'igst_amount', 'tax_amount', 'line_total', 'cost_amount'] as $col) {
                    $row[$col] = Dec::money(Dec::mul($it->{$col}, $ratio));
                }
                if ($it->product_tag_id) {
                    $tag = $this->inventory->lockAvailableTag((int) $it->product_tag_id, (int) $p->location_id);
                    $this->inventory->tagOut($tag, 'returned_to_supplier', 'purchase_return', $ref);
                    $row['cost_amount'] = $tag->cost_amount;
                } else {
                    $res = $this->inventory->takeFromPool($product, (int) $p->location_id, ['quantity' => $qty, 'gross_weight' => Dec::weight(Dec::mul($it->gross_weight, $ratio)), 'net_weight' => $net, 'fine_weight' => Dec::weight(Dec::mul($it->fine_weight, $ratio))], 'purchase_return', $ref);
                    $row['cost_amount'] = $res['cost_amount'];
                }
                PurchaseReturnItem::create([
                    'purchase_return_id' => $ret->id, 'purchase_item_id' => $it->id, 'quantity' => $qty,
                    'gross_weight' => Dec::weight(Dec::mul($it->gross_weight, $ratio)), 'net_weight' => $net,
                    'fine_weight' => Dec::weight(Dec::mul($it->fine_weight, $ratio)), 'taxable_amount' => $row['taxable_amount'],
                    'tax_rate' => $it->tax_rate, 'cgst_amount' => $row['cgst_amount'], 'sgst_amount' => $row['sgst_amount'],
                    'igst_amount' => $row['igst_amount'], 'tax_amount' => $row['tax_amount'], 'total_amount' => $row['line_total'], 'cost_amount' => $row['cost_amount'],
                ]);
                $it->forceFill(['returned_quantity' => Dec::add($it->returned_quantity, $qty), 'returned_net_weight' => Dec::weight(Dec::add($it->returned_net_weight, $net))])->save();
                foreach (['taxable_amount', 'cgst_amount', 'sgst_amount', 'igst_amount', 'tax_amount', 'cost_amount'] as $k) {
                    $sum[$k] = Dec::add($sum[$k], $row[$k]);
                }
                $sum['total_amount'] = Dec::add($sum['total_amount'], $row['line_total']);
            }
            $ret->forceFill(array_map(fn ($v) => Dec::money($v), $sum) + ['tax_rate' => '0'])->save();
            $this->ledger->supplier((int) $p->supplier_id, 'purchase_return', $ret->total_amount, '0', 'purchase_return', $ret->id, "Debit note {$ret->return_number}");
            $variance = Dec::money(Dec::sub($ret->taxable_amount, $ret->cost_amount));
            $this->journal->post("Purchase return {$ret->return_number}", 'purchase_return', $ret->id, [
                ['2000', $ret->total_amount, '0', 'Debit note'],
                ['1200', '0', $ret->cost_amount, 'Stock returned'],
                ['1300', '0', $ret->tax_amount, 'Input GST reversed'],
                ['5100', Dec::neg($variance), '0', 'Cost variance'],
            ], (int) $p->location_id);
            $p->forceFill(['returned_amount' => Dec::money(Dec::add($p->returned_amount, $ret->total_amount)), 'balance_amount' => Dec::money(Dec::max(Dec::sub($p->balance_amount, $ret->total_amount), '0'))])->save();
            $this->audit->log('purchase.returned', $ret, null, ['total' => $ret->total_amount], $reason);

            return $ret;
        });
    }
}
