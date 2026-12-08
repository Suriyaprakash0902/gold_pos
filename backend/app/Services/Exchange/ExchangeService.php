<?php

namespace App\Services\Exchange;

use App\Models\Customer;
use App\Models\ExchangeItem;
use App\Models\ExchangeTransaction;
use App\Models\Metal;
use App\Models\OldMetalBatch;
use App\Models\Purity;
use App\Models\Sale;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Access\AccessService;
use App\Services\Approvals\ApprovalService;
use App\Services\Audit\AuditService;
use App\Services\Finance\JournalService;
use App\Services\Finance\LedgerService;
use App\Services\Finance\PaymentService;
use App\Services\Inventory\InventoryService;
use App\Services\Pricing\PricingEngine;
use App\Services\Rates\RateService;
use App\Services\Support\NumberService;
use App\Support\Decimal\Dec;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ExchangeService
{
    public function __construct(
        private TenantContext $ctx,
        private PricingEngine $engine,
        private RateService $rates,
        private AccessService $access,
        private InventoryService $inventory,
        private NumberService $numbers,
        private LedgerService $ledger,
        private JournalService $journal,
        private PaymentService $payments,
        private AuditService $audit,
    ) {}

    /** Value one old-metal item using today's buying rate (fine or purity basis). */
    public function valueItem(array $in): array
    {
        $metal = Metal::findOrFail($in['metal_id']);
        $basis = $in['rate_basis'] ?? 'fine';
        $purity = ! empty($in['purity_id']) ? Purity::where('metal_id', $metal->id)->findOrFail($in['purity_id']) : null;

        if ($basis === 'purity') {
            if (! $purity) {
                throw ValidationException::withMessages(['purity_id' => 'Select the purity for purity-based valuation.']);
            }
            $r = $this->rates->requireForBilling($purity, 'buy');
            $systemRate = $r['rate_per_gram'];
            $rateId = $r['metal_rate_id'];
        } else {
            $r = $this->rates->fineBuyRate($metal->id);
            if (! $r || ! $r['is_current']) {
                throw ValidationException::withMessages(['rate' => "Today's {$metal->name} buying rate is not set."]);
            }
            $systemRate = $r['fine_rate_per_gram'];
            $rateId = $r['metal_rate_id'];
        }
        $rate = isset($in['rate']) && $in['rate'] !== '' && $in['rate'] !== null ? Dec::rate($in['rate']) : $systemRate;
        $overridden = Dec::cmp($rate, $systemRate) !== 0;
        if ($overridden && ! $this->access->has(auth()->user(), 'exchange.approve') && ! $this->access->has(auth()->user(), 'metal_rates.override')) {
            throw new AuthorizationException('You cannot change the exchange buying rate.');
        }
        $fineness = $in['tested_fineness'] ?? $purity?->fineness;
        if (! $fineness) {
            throw ValidationException::withMessages(['tested_fineness' => 'Enter the tested purity (fineness).']);
        }

        $calc = $this->engine->exchange([
            'gross_weight' => $in['gross_weight'] ?? '0', 'stone_weight' => $in['stone_weight'] ?? '0',
            'other_weight' => $in['other_weight'] ?? '0', 'deduction_type' => $in['deduction_type'] ?? 'none',
            'deduction_value' => $in['deduction_value'] ?? '0', 'tested_fineness' => $fineness,
            'rate_basis' => $basis, 'rate' => $rate, 'testing_charge' => $in['testing_charge'] ?? '0',
            'melting_charge' => $in['melting_charge'] ?? '0', 'other_deduction' => $in['other_deduction'] ?? '0',
        ]);
        if (! Dec::gt($calc['net_weight'], '0')) {
            throw ValidationException::withMessages(['gross_weight' => 'Enter the old item weight.']);
        }

        return $calc + [
            'metal_id' => $metal->id, 'metal' => $metal->name, 'purity_id' => $purity?->id,
            'description' => $in['description'] ?? "Old {$metal->name}", 'declared_purity' => $in['declared_purity'] ?? $purity?->label,
            'system_rate' => $systemRate, 'rate_overridden' => $overridden, 'metal_rate_id' => $rateId,
        ];
    }

    private function threshold(): string
    {
        return (string) (Tenant::find($this->ctx->requireTenant())?->effectiveSettings()['require_exchange_approval_above'] ?? '100000');
    }

    private function needsApproval(string $credit, array $values, User $user): bool
    {
        if ($this->access->has($user, 'exchange.approve')) {
            return false;
        }
        $overridden = collect($values)->contains(fn ($v) => $v['rate_overridden']);

        return $overridden || Dec::gt($credit, $this->threshold());
    }

    private function build(Customer $customer, array $items, array $meta, string $mode, User $user, ?Sale $sale = null): ExchangeTransaction
    {
        if (! $items) {
            throw ValidationException::withMessages(['items' => 'Add at least one old metal item.']);
        }
        $values = array_map(fn ($i) => $this->valueItem($i), $items);
        $tot = fn ($k) => array_reduce($values, fn ($c, $v) => Dec::add($c, $v[$k]), '0');
        $credit = Dec::money($tot('credit_amount'));
        // KYC for high-value purchases from the public (cash transaction limits).
        if (Dec::gt($credit, '200000') && empty($meta['id_proof_number']) && empty($customer->id_proof_number)) {
            throw ValidationException::withMessages(['id_proof_number' => 'Customer ID proof is required for old metal above ₹2,00,000.']);
        }
        $ex = ExchangeTransaction::create([
            'exchange_number' => $this->numbers->next('exchange'),
            'mode' => $mode, 'customer_id' => $customer->id, 'sale_id' => $sale?->id, 'status' => 'draft',
            'total_gross_weight' => Dec::weight($tot('gross_weight')), 'total_net_weight' => Dec::weight($tot('recoverable_weight')),
            'total_fine_weight' => Dec::weight($tot('fine_weight')), 'total_value' => Dec::money($tot('exchange_value')),
            'total_charges' => Dec::money($tot('total_charges')), 'credit_amount' => $credit,
            'id_proof_type' => $meta['id_proof_type'] ?? null, 'id_proof_number' => $meta['id_proof_number'] ?? null,
            'remarks' => $meta['remarks'] ?? null, 'created_by' => $user->id,
        ]);
        foreach ($values as $idx => $v) {
            ExchangeItem::create([
                'exchange_transaction_id' => $ex->id, 'metal_id' => $v['metal_id'], 'purity_id' => $v['purity_id'],
                'description' => substr($v['description'], 0, 200), 'declared_purity' => $v['declared_purity'],
                'tested_fineness' => $v['tested_fineness'], 'gross_weight' => $v['gross_weight'], 'stone_weight' => $v['stone_weight'],
                'other_weight' => $v['other_weight'], 'net_weight' => $v['net_weight'], 'deduction_type' => $v['deduction_type'],
                'deduction_value' => $v['deduction_value'], 'deduction_weight' => $v['deduction_weight'],
                'recoverable_weight' => $v['recoverable_weight'], 'fine_weight' => $v['fine_weight'], 'rate_basis' => $v['rate_basis'],
                'rate' => $v['rate'], 'metal_rate_id' => $v['metal_rate_id'], 'exchange_value' => $v['exchange_value'],
                'testing_charge' => $v['testing_charge'], 'melting_charge' => $v['melting_charge'],
                'other_deduction' => $v['other_deduction'], 'credit_amount' => $v['credit_amount'],
                'photo_path' => $items[$idx]['photo_path'] ?? null,
            ]);
        }
        $ex->setAttribute('_needs_approval', $this->needsApproval($credit, $values, $user));

        return $ex;
    }

    /** Exchange inside a POS / Quick Sale bill – must be within the user's approval authority. */
    public function createInline(Customer $customer, array $items, array $meta, Sale $sale, User $user): ExchangeTransaction
    {
        $ex = $this->build($customer, $items, $meta, 'exchange', $user, $sale);
        if ($ex->getAttribute('_needs_approval')) {
            throw ValidationException::withMessages(['exchange_items' => "Exchange credit ₹{$ex->credit_amount} needs manager approval. Create it from the Exchange screen, get approval, then apply it to this bill."]);
        }
        $ex->offsetUnset('_needs_approval');
        $this->markApproved($ex, $user);

        return $ex;
    }

    /** Standalone exchange / old-metal purchase. */
    public function createStandalone(Customer $customer, array $items, array $meta, User $user): ExchangeTransaction
    {
        return DB::transaction(function () use ($customer, $items, $meta, $user) {
            $ex = $this->build($customer, $items, $meta, $meta['mode'] ?? 'exchange', $user);
            $needs = $ex->getAttribute('_needs_approval');
            $ex->offsetUnset('_needs_approval');
            if ($needs) {
                $ex->forceFill(['status' => 'pending_approval'])->save();
                app(ApprovalService::class)->request('exchange', "Old metal {$ex->exchange_number} – ₹{$ex->credit_amount}",
                    $meta['reason'] ?? ($meta['remarks'] ?? 'Exchange value above limit / rate changed'), ['exchange_id' => $ex->id], $ex, $ex->credit_amount);
            } else {
                $this->markApproved($ex, $user);
            }
            $this->audit->log('exchange.created', $ex, null, ['credit' => $ex->credit_amount, 'status' => $ex->status]);

            return $ex->fresh('items');
        });
    }

    /** Approval → old metal enters stock as separate batches. */
    public function markApproved(ExchangeTransaction $ex, User $approver): void
    {
        $ex->forceFill(['status' => 'approved', 'approved_by' => $approver->id, 'approved_at' => now()])->save();
        foreach (ExchangeItem::where('exchange_transaction_id', $ex->id)->get() as $item) {
            $batch = OldMetalBatch::create([
                'location_id' => $ex->location_id, 'batch_number' => $this->numbers->next('old_metal', (int) $ex->location_id),
                'metal_id' => $item->metal_id, 'purity_id' => $item->purity_id, 'source' => 'exchange', 'exchange_item_id' => $item->id,
                'description' => $item->description, 'gross_weight' => $item->gross_weight, 'net_weight' => $item->net_weight,
                'recoverable_weight' => $item->recoverable_weight, 'tested_fineness' => $item->tested_fineness,
                'fine_weight' => $item->fine_weight, 'cost_amount' => $item->credit_amount, 'status' => 'tested',
            ]);
            $item->forceFill(['old_metal_batch_id' => $batch->id])->save();
            $this->inventory->oldMetalMovement($batch, 'exchange_in', 1, "Exchange {$ex->exchange_number}", 'exchange', $ex->id);
        }
    }

    public function reject(ExchangeTransaction $ex): void
    {
        $ex->forceFill(['status' => 'rejected'])->save();
    }

    public function availableCredit(ExchangeTransaction $ex): string
    {
        if ($ex->status !== 'approved') {
            throw ValidationException::withMessages(['exchange_ids' => "Exchange {$ex->exchange_number} is {$ex->status}, not approved."]);
        }

        return Dec::money(Dec::sub($ex->credit_amount, Dec::add($ex->applied_amount, $ex->payout_amount, $ex->advance_amount)));
    }

    public function applyToSale(ExchangeTransaction $ex, Sale $sale, string $max): string
    {
        $amt = Dec::money(Dec::min($this->availableCredit($ex), Dec::max($max, '0')));
        $ex->forceFill(['applied_amount' => Dec::money(Dec::add($ex->applied_amount, $amt)), 'sale_id' => $sale->id])->save();
        $this->closeIfUsed($ex);

        return $amt;
    }

    /** Remaining credit after a bill: cash payout or customer advance (never discarded). */
    public function settleExcess(ExchangeTransaction $ex, string $method, string $max, Customer $customer, ?Sale $sale = null): string
    {
        $ex->refresh();
        if ($ex->status !== 'approved') {
            return '0.00';
        }
        $amt = Dec::money(Dec::min($this->availableCredit($ex), $max));
        if (! Dec::gt($amt, '0')) {
            return '0.00';
        }
        if ($method === 'payout') {
            $p = $this->payments->record([
                'direction' => 'out', 'purpose' => 'payout', 'method' => 'cash', 'amount' => $amt, 'customer_id' => $customer->id,
                'reference_type' => 'exchange', 'reference_id' => $ex->id, 'notes' => "Old metal payout {$ex->exchange_number}",
            ]);
            $ex->forceFill(['payout_amount' => Dec::money(Dec::add($ex->payout_amount, $amt))])->save();
            $this->journal->post("Old metal payout {$ex->exchange_number}", 'exchange', $ex->id, [['1210', $amt, '0'], ['1000', '0', $amt]]);
            $this->ledger->customer($customer->id, 'exchange_payout', $amt, $amt, 'payment', $p->id, "Old metal {$ex->exchange_number} paid in cash");
        } elseif ($method === 'advance') {
            if ($customer->is_walk_in) {
                throw ValidationException::withMessages(['customer_id' => 'Select a customer to keep the credit as advance.']);
            }
            $this->ledger->customerAdvance($customer->id, $amt, 'exchange', $ex->id, "Old metal credit {$ex->exchange_number}");
            $ex->forceFill(['advance_amount' => Dec::money(Dec::add($ex->advance_amount, $amt))])->save();
            $this->journal->post("Old metal credit to advance {$ex->exchange_number}", 'exchange', $ex->id, [['1210', $amt, '0'], ['2100', '0', $amt]]);
        } else {
            throw ValidationException::withMessages(['settlement' => 'Invalid settlement method.']);
        }
        $this->closeIfUsed($ex);

        return $amt;
    }

    private function closeIfUsed(ExchangeTransaction $ex): void
    {
        if (Dec::isZero($this->availableCredit($ex))) {
            $ex->forceFill(['status' => 'settled', 'settled_at' => now()])->save();
        }
    }

    /** Old metal batch lifecycle: tested → approved → sent_for_melting → refined / converted / sold. */
    public function transitionBatch(OldMetalBatch $b, string $to, ?string $outputFine, ?string $notes, User $user): OldMetalBatch
    {
        $allowed = [
            'received' => ['pending_testing', 'tested', 'returned'],
            'pending_testing' => ['tested', 'returned'],
            'tested' => ['approved', 'sent_for_melting', 'sold'],
            'approved' => ['sent_for_melting', 'sold'],
            'sent_for_melting' => ['refined', 'converted'],
            'refined' => ['converted', 'sold'],
        ];
        if (! in_array($to, $allowed[$b->status] ?? [], true)) {
            throw ValidationException::withMessages(['status' => "Cannot move batch from {$b->status} to {$to}."]);
        }

        return DB::transaction(function () use ($b, $to, $outputFine, $notes, $user) {
            $b = OldMetalBatch::whereKey($b->id)->lockForUpdate()->firstOrFail();
            $from = $b->status;
            $out = $outputFine !== null ? Dec::weight($outputFine) : $b->fine_weight;
            if (Dec::gt($out, $b->fine_weight)) {
                throw ValidationException::withMessages(['output_fine_weight' => 'Output fine weight cannot exceed input fine weight.']);
            }
            \App\Models\MetalConversionTransaction::create([
                'location_id' => $b->location_id, 'old_metal_batch_id' => $b->id,
                'type' => match ($to) { 'refined' => 'refining', 'converted' => 'conversion', 'sold' => 'sale', default => 'melting' },
                'from_status' => $from, 'to_status' => $to, 'input_fine_weight' => $b->fine_weight, 'output_fine_weight' => $out,
                'loss_weight' => Dec::weight(Dec::sub($b->fine_weight, $out)), 'notes' => $notes, 'created_by' => $user->id,
            ]);
            if (in_array($to, ['converted', 'sold', 'returned'], true)) {
                $this->inventory->oldMetalMovement($b, $to === 'converted' ? 'conversion' : 'melting', -1, $notes);
            }
            $b->forceFill(['status' => $to, 'output_fine_weight' => in_array($to, ['refined', 'converted'], true) ? $out : $b->output_fine_weight])->save();
            $this->audit->log('old_metal.status', $b, ['status' => $from], ['status' => $to], $notes);

            return $b;
        });
    }
}
