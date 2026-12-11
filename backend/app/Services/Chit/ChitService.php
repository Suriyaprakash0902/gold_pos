<?php

namespace App\Services\Chit;

use App\Models\ChitEnrollment;
use App\Models\ChitInstallment;
use App\Models\ChitScheme;
use App\Models\Customer;
use App\Models\Purity;
use App\Models\Sale;
use App\Models\User;
use App\Services\Audit\AuditService;
use App\Services\Finance\JournalService;
use App\Services\Finance\LedgerService;
use App\Services\Finance\PaymentService;
use App\Services\Rates\RateService;
use App\Services\Support\NumberService;
use App\Support\Decimal\Dec;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Chit / jewellery savings schemes.
 *
 *  amount scheme: customer pays a fixed amount every month; at maturity they get total paid + bonus
 *                 (bonus = N instalments, a fixed ₹ amount, or a % of the amount paid).
 *  weight scheme: every instalment buys gold at that day's selling rate; at maturity the accumulated
 *                 grams (+ bonus grams) are valued at the redemption-day rate.
 *
 * Accounting: instalments are a liability (2150) until the member redeems them against a sale
 * (Dr 2150 / Dr 6200 bonus / Cr 1100 receivable / Cr 2100 any balance to advance) or closes early
 * (Dr 2150 / Cr cash refund / Cr 4920 closure charge).
 */
class ChitService
{
    public function __construct(
        private TenantContext $ctx,
        private RateService $rates,
        private PaymentService $payments,
        private LedgerService $ledger,
        private JournalService $journal,
        private NumberService $numbers,
        private AuditService $audit,
    ) {}

    // ================================================================== enrolment

    public function enroll(ChitScheme $scheme, Customer $customer, array $d, User $user): ChitEnrollment
    {
        if (! $scheme->is_active) {
            throw ValidationException::withMessages(['chit_scheme_id' => "Scheme {$scheme->name} is not active."]);
        }
        if ($customer->is_walk_in) {
            throw ValidationException::withMessages(['customer_id' => 'Select a registered customer to enrol.']);
        }

        return DB::transaction(function () use ($scheme, $customer, $d, $user) {
            $start = CarbonImmutable::parse($d['start_date'] ?? now('Asia/Kolkata')->toDateString())->startOfDay();
            $e = ChitEnrollment::create([
                'enrollment_number' => $this->numbers->next('chit'),
                'chit_scheme_id' => $scheme->id,
                'customer_id' => $customer->id,
                'scheme_type' => $scheme->scheme_type,
                'installment_amount' => $scheme->installment_amount,
                'duration_months' => $scheme->duration_months,
                'bonus_type' => $scheme->bonus_type,
                'bonus_value' => $scheme->bonus_value,
                'purity_id' => $scheme->purity_id,
                'allow_early_redemption' => $scheme->allow_early_redemption,
                'start_date' => $start->toDateString(),
                'maturity_date' => $start->addMonthsNoOverflow($scheme->duration_months)->toDateString(),
                'status' => 'active',
                'nominee' => $d['nominee'] ?? null,
                'notes' => $d['notes'] ?? null,
                'created_by' => $user->id,
            ]);
            $this->audit->log('chit.enrolled', $e, null, ['scheme' => $scheme->code, 'customer_id' => $customer->id]);
            if (! empty($d['payments'])) {
                $this->collect($e, 1, $d['payments'], $user);
            }

            return $e->fresh();
        });
    }

    // ================================================================== instalments

    /** Collect $months instalments in one receipt. Tender total must equal months × instalment. */
    public function collect(ChitEnrollment $e, int $months, array $tenders, User $user): array
    {
        return DB::transaction(function () use ($e, $months, $tenders, $user) {
            $e = ChitEnrollment::whereKey($e->id)->lockForUpdate()->firstOrFail();
            if ($e->status !== 'active') {
                throw ValidationException::withMessages(['status' => "Membership {$e->enrollment_number} is {$e->status} – no more instalments can be collected."]);
            }
            $remaining = $e->duration_months - $e->installments_paid;
            if ($months < 1 || $months > $remaining) {
                throw ValidationException::withMessages(['months' => "Only {$remaining} instalment(s) are left on this membership."]);
            }
            $expected = Dec::money(Dec::mul($e->installment_amount, (string) $months));
            $paid = $this->payments->validateTenders($tenders);
            if (Dec::cmp($paid, $expected) !== 0) {
                throw ValidationException::withMessages(['payments' => "Collect exactly ₹{$expected} for {$months} instalment(s) (entered ₹{$paid})."]);
            }

            // Weight scheme: each instalment buys metal at today's selling rate.
            $rate = null;
            $perWeight = '0';
            if ($e->scheme_type === 'weight') {
                $rate = $this->rates->requireForBilling(Purity::findOrFail($e->purity_id), 'sell')['rate_per_gram'];
                $perWeight = Dec::weight(Dec::div($e->installment_amount, $rate));
            }

            $receipt = $this->numbers->next('chit_receipt');
            $paymentRows = [];
            foreach ($tenders as $t) {
                $paymentRows[] = $this->payments->record([
                    'direction' => 'in', 'purpose' => 'chit', 'method' => $t['method'], 'amount' => $t['amount'],
                    'reference_no' => $t['reference_no'] ?? null, 'customer_id' => $e->customer_id,
                    'reference_type' => 'chit_enrollment', 'reference_id' => $e->id,
                    'notes' => "Chit {$e->enrollment_number} instalment ({$receipt})",
                ]);
            }
            $rows = [];
            for ($i = 1; $i <= $months; $i++) {
                $rows[] = ChitInstallment::create([
                    'location_id' => $this->ctx->requireLocation(),
                    'chit_enrollment_id' => $e->id, 'installment_no' => $e->installments_paid + $i,
                    'amount' => $e->installment_amount, 'rate_per_gram' => $rate, 'weight' => $perWeight,
                    'receipt_number' => $receipt, 'payment_id' => $paymentRows[0]->id ?? null,
                    'status' => 'paid', 'paid_at' => now(), 'created_by' => $user->id,
                ]);
            }
            $count = $e->installments_paid + $months;
            $e->forceFill([
                'installments_paid' => $count,
                'total_paid' => Dec::money(Dec::add($e->total_paid, $expected)),
                'total_weight' => Dec::weight(Dec::add($e->total_weight, Dec::mul($perWeight, (string) $months))),
                'status' => $count >= $e->duration_months ? 'matured' : 'active',
            ])->save();

            $lines = [];
            foreach ($paymentRows as $p) {
                $lines[] = [JournalService::METHOD_ACCOUNT[$p->method], $p->amount, '0', strtoupper($p->method)];
            }
            $lines[] = ['2150', '0', $expected, "Chit {$e->enrollment_number}"];
            $this->journal->post("Chit instalment {$receipt} – {$e->enrollment_number}", 'chit_enrollment', $e->id, $lines);
            $this->audit->log('chit.installment_collected', $e, null, ['receipt' => $receipt, 'months' => $months, 'amount' => $expected]);

            return ['receipt_number' => $receipt, 'amount' => $expected, 'months' => $months, 'enrollment' => $e->fresh(), 'installments' => $rows];
        });
    }

    // ================================================================== valuation

    /**
     * What the membership is worth if redeemed now.
     * $strictRate = true (checkout) requires today's rate; false (screens) uses the latest rate.
     */
    public function valuation(ChitEnrollment $e, bool $strictRate = false): array
    {
        $full = $e->installments_paid >= $e->duration_months;
        $out = [
            'eligible' => false, 'reason' => null, 'full_term' => $full,
            'total_paid' => Dec::money($e->total_paid), 'weight' => Dec::weight($e->total_weight),
            'bonus_weight' => '0.000', 'rate' => null, 'bonus' => '0.00', 'value' => Dec::money($e->total_paid),
        ];
        if (in_array($e->status, ['redeemed', 'closed', 'cancelled'], true)) {
            return ['reason' => "Membership is {$e->status}."] + $out;
        }
        if ($e->installments_paid < 1) {
            return ['reason' => 'No instalments paid yet.'] + $out;
        }
        if (! $full && ! $e->allow_early_redemption) {
            $left = $e->duration_months - $e->installments_paid;

            return ['reason' => "{$left} instalment(s) still due before it can be redeemed."] + $out;
        }

        if ($e->scheme_type === 'weight') {
            $purity = Purity::findOrFail($e->purity_id);
            $r = $strictRate ? $this->rates->requireForBilling($purity, 'sell') : $this->rates->resolve($purity, 'sell');
            if (! $r) {
                return ['reason' => "No {$purity->label} selling rate is set."] + $out;
            }
            $bonusW = '0';
            if ($full) {
                $bonusW = match ($e->bonus_type) {
                    'installments' => Dec::mul(Dec::div($e->total_weight, (string) $e->duration_months), $e->bonus_value),
                    'fixed' => $e->bonus_value,
                    'percent' => Dec::percent($e->total_weight, $e->bonus_value),
                    default => '0',
                };
            }
            $bonusW = Dec::weight($bonusW);
            $value = Dec::money(Dec::mul(Dec::add($e->total_weight, $bonusW), $r['rate_per_gram']));

            return ['eligible' => true, 'bonus_weight' => $bonusW, 'rate' => $r['rate_per_gram'],
                'bonus' => Dec::money(Dec::sub($value, $e->total_paid)), 'value' => $value] + $out;
        }

        $bonus = '0';
        if ($full) {
            $bonus = match ($e->bonus_type) {
                'installments' => Dec::mul($e->installment_amount, $e->bonus_value),
                'fixed' => $e->bonus_value,
                'percent' => Dec::percent($e->total_paid, $e->bonus_value),
                default => '0',
            };
        }
        $bonus = Dec::money($bonus);

        return ['eligible' => true, 'bonus' => $bonus, 'value' => Dec::money(Dec::add($e->total_paid, $bonus))] + $out;
    }

    /** Instalments that should have been paid by today but are not. */
    public function dueInfo(ChitEnrollment $e): array
    {
        $start = CarbonImmutable::parse($e->start_date);
        $today = CarbonImmutable::now('Asia/Kolkata')->startOfDay();
        $expected = $today->lt($start) ? 0 : min($e->duration_months, (int) $start->diffInMonths($today) + 1);
        $due = $e->status === 'active' ? max(0, $expected - $e->installments_paid) : 0;
        $next = $e->status === 'active' ? $start->addMonthsNoOverflow($e->installments_paid)->toDateString() : null;

        return ['due_installments' => $due, 'due_amount' => Dec::money(Dec::mul($e->installment_amount, (string) $due)), 'next_due_date' => $next];
    }

    // ================================================================== redemption (called inside the sale transaction)

    /**
     * Lock and value the memberships a bill wants to redeem.
     *
     * @return array<int, array{enrollment: ChitEnrollment, valuation: array}>
     */
    public function lockForSale(array $ids, Customer $customer, bool $lock): array
    {
        $out = [];
        foreach (array_unique(array_map('intval', $ids)) as $id) {
            // Any branch of the business may redeem (tenant scope + RLS still apply).
            $q = ChitEnrollment::withoutGlobalScope('location')->whereKey($id);
            $e = ($lock ? $q->lockForUpdate() : $q)->first();
            if (! $e) {
                throw ValidationException::withMessages(['chit_ids' => 'Chit membership not found.']);
            }
            if ((int) $e->customer_id !== $customer->id || $customer->is_walk_in) {
                throw ValidationException::withMessages(['chit_ids' => "Chit {$e->enrollment_number} belongs to another customer."]);
            }
            $v = $this->valuation($e, $lock);
            if (! $v['eligible']) {
                throw ValidationException::withMessages(['chit_ids' => "Chit {$e->enrollment_number}: {$v['reason']}"]);
            }
            $out[] = ['enrollment' => $e, 'valuation' => $v];
        }

        return $out;
    }

    /** Split the total chit value over the bill: $payable is what is left after exchange credit. */
    public static function allocate(array $chits, string $payable): array
    {
        $left = Dec::max($payable, '0');
        foreach ($chits as &$c) {
            $applied = Dec::money(Dec::min($c['valuation']['value'], $left));
            $c['applied'] = $applied;
            $c['to_advance'] = Dec::money(Dec::sub($c['valuation']['value'], $applied));
            $left = Dec::sub($left, $applied);
        }
        unset($c);

        return $chits;
    }

    public function redeem(array $c, Sale $sale): void
    {
        /** @var ChitEnrollment $e */
        $e = $c['enrollment'];
        $v = $c['valuation'];
        $applied = $c['applied'];
        $toAdvance = $c['to_advance'];
        $e->forceFill([
            'status' => 'redeemed', 'bonus_amount' => $v['bonus'], 'redeemed_value' => $v['value'],
            'redeemed_applied' => $applied, 'redeemed_to_advance' => $toAdvance,
            'redeemed_sale_id' => $sale->id, 'redeemed_at' => now(),
        ])->save();

        if (Dec::gt($applied, '0')) {
            $this->ledger->customer((int) $e->customer_id, 'chit_redeemed', '0', $applied, 'sale', $sale->id, "Chit {$e->enrollment_number} redeemed");
        }
        if (Dec::gt($toAdvance, '0')) {
            $this->ledger->customerAdvance((int) $e->customer_id, $toAdvance, 'chit_enrollment', $e->id, "Chit {$e->enrollment_number} balance kept as advance");
        }
        $this->journal->post("Chit {$e->enrollment_number} redeemed on {$sale->invoice_number}", 'chit_enrollment', $e->id, [
            ['2150', $e->total_paid, '0', 'Chit deposits released'],
            ['6200', $v['bonus'], '0', 'Scheme bonus'],
            ['1100', '0', $applied, 'Applied to invoice'],
            ['2100', '0', $toAdvance, 'Balance to customer advance'],
        ]);
        $this->audit->log('chit.redeemed', $e, null, ['sale' => $sale->invoice_number, 'value' => $v['value'], 'applied' => $applied, 'to_advance' => $toAdvance]);
    }

    /** Invoice cancelled: give the membership back to the customer exactly as it was. */
    public function reverseRedemption(Sale $sale): void
    {
        foreach (ChitEnrollment::withoutGlobalScope('location')->where('redeemed_sale_id', $sale->id)->lockForUpdate()->get() as $e) {
            if (Dec::gt($e->redeemed_to_advance, '0')) {
                $this->ledger->customerAdvance((int) $e->customer_id, Dec::neg($e->redeemed_to_advance), 'chit_enrollment', $e->id, "Chit {$e->enrollment_number} redemption reversed");
            }
            if (Dec::gt($e->redeemed_applied, '0')) {
                $this->ledger->customer((int) $e->customer_id, 'chit_reversed', $e->redeemed_applied, '0', 'sale', $sale->id, "Chit {$e->enrollment_number} restored");
            }
            $this->journal->post("Chit {$e->enrollment_number} restored (cancelled {$sale->invoice_number})", 'chit_enrollment', $e->id, [
                ['1100', $e->redeemed_applied, '0'], ['2100', $e->redeemed_to_advance, '0'],
                ['2150', '0', $e->total_paid], ['6200', '0', $e->bonus_amount],
            ], (int) $sale->location_id);
            $e->forceFill([
                'status' => $e->installments_paid >= $e->duration_months ? 'matured' : 'active',
                'bonus_amount' => '0', 'redeemed_value' => '0', 'redeemed_applied' => '0', 'redeemed_to_advance' => '0',
                'redeemed_sale_id' => null, 'redeemed_at' => null,
            ])->save();
            $this->audit->log('chit.redemption_reversed', $e, null, ['sale' => $sale->invoice_number]);
        }
    }

    // ================================================================== closure

    public function close(ChitEnrollment $e, array $d, User $user): ChitEnrollment
    {
        return DB::transaction(function () use ($e, $d, $user) {
            $e = ChitEnrollment::whereKey($e->id)->lockForUpdate()->firstOrFail();
            if (! in_array($e->status, ['active', 'matured'], true)) {
                throw ValidationException::withMessages(['status' => "Membership is already {$e->status}."]);
            }
            $charge = Dec::money($d['closure_charge'] ?? '0');
            if (Dec::gt($charge, $e->total_paid)) {
                throw ValidationException::withMessages(['closure_charge' => "Closure charge cannot exceed the amount paid (₹{$e->total_paid})."]);
            }
            $refund = Dec::money(Dec::sub($e->total_paid, $charge));
            $p = null;
            if (Dec::gt($refund, '0')) {
                $this->payments->validateTenders([['method' => $d['method'] ?? '', 'amount' => $refund, 'reference_no' => $d['reference_no'] ?? null]]);
                $p = $this->payments->record([
                    'direction' => 'out', 'purpose' => 'refund', 'method' => $d['method'], 'amount' => $refund,
                    'reference_no' => $d['reference_no'] ?? null, 'customer_id' => $e->customer_id,
                    'reference_type' => 'chit_enrollment', 'reference_id' => $e->id, 'notes' => "Chit {$e->enrollment_number} closed",
                ]);
            }
            if (Dec::gt($e->total_paid, '0')) {
                $this->journal->post("Chit {$e->enrollment_number} closed", 'chit_enrollment', $e->id, [
                    ['2150', $e->total_paid, '0', 'Chit deposits released'],
                    [JournalService::METHOD_ACCOUNT[$p?->method ?? 'cash'], '0', $refund, 'Refund'],
                    ['4920', '0', $charge, 'Closure charge'],
                ]);
            }
            $e->forceFill([
                'status' => Dec::isZero($e->total_paid) ? 'cancelled' : 'closed', 'refund_amount' => $refund, 'closure_charge' => $charge,
                'closed_at' => now(), 'close_reason' => $d['reason'],
            ])->save();
            $this->audit->log('chit.closed', $e, null, ['refund' => $refund, 'charge' => $charge], $d['reason']);

            return $e;
        });
    }
}
