<?php

namespace App\Services\Finance;

use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Services\Support\NumberService;
use App\Support\Decimal\Dec;
use App\Support\Tenancy\TenantContext;
use Illuminate\Validation\ValidationException;

/**
 * One Payment row per method (split payments = several rows). Finalised payments are never deleted;
 * corrections use reversal rows.
 */
class PaymentService
{
    public const TENDER_METHODS = ['cash', 'card', 'upi', 'bank', 'cheque'];

    public function __construct(
        private TenantContext $ctx,
        private NumberService $numbers,
        private CashRegisterService $registers,
    ) {}

    /** Validate a tender list [{method, amount, reference_no}] and return its total. */
    public function validateTenders(array $tenders): string
    {
        $total = '0';
        foreach ($tenders as $i => $t) {
            if (! in_array($t['method'] ?? '', self::TENDER_METHODS, true)) {
                throw ValidationException::withMessages(["payments.{$i}.method" => 'Invalid payment method.']);
            }
            if (! Dec::gt($t['amount'] ?? '0', '0')) {
                throw ValidationException::withMessages(["payments.{$i}.amount" => 'Amount must be greater than zero.']);
            }
            if (in_array($t['method'], ['card', 'upi', 'bank', 'cheque'], true) && empty($t['reference_no'])) {
                throw ValidationException::withMessages(["payments.{$i}.reference_no" => 'Reference / transaction number is required for '.strtoupper($t['method']).'.']);
            }
            $total = Dec::add($total, $t['amount']);
        }

        return Dec::money($total);
    }

    public function record(array $data): Payment
    {
        $method = $data['method'];
        $direction = $data['direction'];
        $session = null;
        if ($method === 'cash') {
            $session = $this->registers->requireSession();
        }
        $p = Payment::create([
            'payment_number' => $this->numbers->next('payment'),
            'direction' => $direction,
            'purpose' => $data['purpose'],
            'method' => $method,
            'amount' => Dec::money($data['amount']),
            'reference_no' => $data['reference_no'] ?? null,
            'status' => 'completed',
            'customer_id' => $data['customer_id'] ?? null,
            'supplier_id' => $data['supplier_id'] ?? null,
            'reference_type' => $data['reference_type'] ?? null,
            'reference_id' => $data['reference_id'] ?? null,
            'cash_register_session_id' => $session?->id,
            'notes' => $data['notes'] ?? null,
            'created_by' => $this->ctx->userId(),
            'paid_at' => now(),
        ]);
        if ($session) {
            $type = match ($data['purpose']) {
                'sale' => 'sale', 'refund' => 'refund', 'expense' => 'expense', 'payout', 'purchase', 'supplier_advance' => 'payout', default => 'receipt',
            };
            $this->registers->move($session, $type, $direction === 'in' ? $p->amount : Dec::neg($p->amount), 'payment', $p->id);
        }
        if (! empty($data['allocate_to'])) {
            [$type, $id] = $data['allocate_to'];
            PaymentAllocation::create(['payment_id' => $p->id, 'allocatable_type' => $type, 'allocatable_id' => $id, 'amount' => $p->amount]);
        }

        return $p;
    }
}
