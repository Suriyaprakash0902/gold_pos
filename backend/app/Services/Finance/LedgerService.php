<?php

namespace App\Services\Finance;

use App\Models\Customer;
use App\Models\CustomerLedger;
use App\Models\Supplier;
use App\Models\SupplierLedger;
use App\Support\Decimal\Dec;
use App\Support\Tenancy\TenantContext;

/**
 * Party sub-ledgers. Customer: debit = customer owes more. Supplier: credit = we owe more.
 * Balances on the master row are updated under row lock in the same transaction.
 */
class LedgerService
{
    public function __construct(private TenantContext $ctx) {}

    public function customer(int $customerId, string $type, string $debit, string $credit, ?string $refType, ?int $refId, string $desc): void
    {
        $c = Customer::whereKey($customerId)->lockForUpdate()->firstOrFail();
        $new = Dec::money(Dec::sub(Dec::add($c->balance, $debit), $credit));
        $c->forceFill(['balance' => $new])->save();
        CustomerLedger::create([
            'location_id' => $this->ctx->locationId(), 'customer_id' => $customerId, 'entry_type' => $type,
            'reference_type' => $refType, 'reference_id' => $refId, 'debit' => Dec::money($debit), 'credit' => Dec::money($credit),
            'balance_after' => $new, 'description' => $desc, 'created_by' => $this->ctx->userId(),
        ]);
    }

    /** Change a customer's advance/credit-note balance (never below zero). */
    public function customerAdvance(int $customerId, string $delta, ?string $refType, ?int $refId, string $desc): void
    {
        $c = Customer::whereKey($customerId)->lockForUpdate()->firstOrFail();
        $new = Dec::money(Dec::add($c->advance_balance, $delta));
        if (Dec::isNeg($new)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['advance_applied' => "Customer advance balance is only ₹{$c->advance_balance}."]);
        }
        $c->forceFill(['advance_balance' => $new])->save();
        CustomerLedger::create([
            'location_id' => $this->ctx->locationId(), 'customer_id' => $customerId,
            'entry_type' => Dec::isNeg($delta) ? 'advance_used' : 'advance_received',
            'reference_type' => $refType, 'reference_id' => $refId,
            'debit' => Dec::isNeg($delta) ? Dec::money(Dec::abs($delta)) : '0.00',
            'credit' => Dec::isNeg($delta) ? '0.00' : Dec::money($delta),
            'balance_after' => $c->balance, 'description' => $desc.' (advance balance ₹'.$new.')', 'created_by' => $this->ctx->userId(),
        ]);
    }

    public function supplier(int $supplierId, string $type, string $debit, string $credit, ?string $refType, ?int $refId, string $desc): void
    {
        $s = Supplier::whereKey($supplierId)->lockForUpdate()->firstOrFail();
        $new = Dec::money(Dec::sub(Dec::add($s->balance, $credit), $debit));
        $s->forceFill(['balance' => $new])->save();
        SupplierLedger::create([
            'location_id' => $this->ctx->locationId(), 'supplier_id' => $supplierId, 'entry_type' => $type,
            'reference_type' => $refType, 'reference_id' => $refId, 'debit' => Dec::money($debit), 'credit' => Dec::money($credit),
            'balance_after' => $new, 'description' => $desc, 'created_by' => $this->ctx->userId(),
        ]);
    }
}
