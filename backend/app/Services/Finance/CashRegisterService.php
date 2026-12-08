<?php

namespace App\Services\Finance;

use App\Models\CashRegister;
use App\Models\CashRegisterMovement;
use App\Models\CashRegisterSession;
use App\Services\Approvals\ApprovalService;
use App\Services\Audit\AuditService;
use App\Support\Decimal\Dec;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CashRegisterService
{
    public function __construct(private TenantContext $ctx, private AuditService $audit) {}

    /** The open session the current user operates at the current location. */
    public function currentSession(?int $userId = null, bool $lock = false): ?CashRegisterSession
    {
        $q = CashRegisterSession::atCurrentLocation()->where('opened_by', $userId ?? $this->ctx->userId())->where('status', 'open');

        return ($lock ? $q->lockForUpdate() : $q)->latest('id')->first();
    }

    public function requireSession(): CashRegisterSession
    {
        $s = $this->currentSession(null, true);
        if (! $s) {
            throw ValidationException::withMessages(['cash_register' => 'Open your cash register before accepting cash.']);
        }

        return $s;
    }

    public function open(int $registerId, string $openingCash, ?string $notes): CashRegisterSession
    {
        return DB::transaction(function () use ($registerId, $openingCash, $notes) {
            $reg = CashRegister::atCurrentLocation()->whereKey($registerId)->where('is_active', true)->lockForUpdate()->firstOrFail();
            if (CashRegisterSession::where('cash_register_id', $reg->id)->where('status', '<>', 'closed')->exists()) {
                throw ValidationException::withMessages(['cash_register_id' => 'This register is already open or awaiting closing approval.']);
            }
            if ($this->currentSession()) {
                throw ValidationException::withMessages(['cash_register_id' => 'You already have an open register.']);
            }
            $s = CashRegisterSession::create([
                'cash_register_id' => $reg->id, 'status' => 'open', 'opening_cash' => Dec::money($openingCash),
                'expected_cash' => Dec::money($openingCash), 'opened_by' => $this->ctx->userId(), 'opened_at' => now(), 'notes' => $notes,
            ]);
            $this->move($s, 'opening', Dec::money($openingCash), null, null, 'Opening balance');
            $this->audit->log('cash_register.opened', $s, null, ['opening_cash' => $s->opening_cash]);

            return $s;
        });
    }

    /** Record cash in (+) / out (−) against the session. Caller holds the transaction. */
    public function move(CashRegisterSession $s, string $type, string $amount, ?string $refType, ?int $refId, ?string $notes = null): void
    {
        if ($type !== 'opening' && Dec::isZero($amount)) {
            return;
        }
        CashRegisterMovement::create([
            'location_id' => $s->location_id, 'cash_register_session_id' => $s->id, 'type' => $type,
            'amount' => Dec::money($amount), 'reference_type' => $refType, 'reference_id' => $refId,
            'notes' => $notes, 'created_by' => $this->ctx->userId(),
        ]);
        if ($type !== 'opening') {
            $new = Dec::money(Dec::add($s->expected_cash, $amount));
            if (Dec::isNeg($new)) {
                throw ValidationException::withMessages(['amount' => "Not enough cash in the register (expected ₹{$s->expected_cash})."]);
            }
            $s->forceFill(['expected_cash' => $new])->save();
        }
    }

    public function summary(CashRegisterSession $s): array
    {
        $rows = CashRegisterMovement::where('cash_register_session_id', $s->id)
            ->selectRaw('type, SUM(amount) AS total, COUNT(*) AS cnt')->groupBy('type')->get();
        $by = $rows->mapWithKeys(fn ($r) => [$r->type => ['total' => Dec::money($r->total), 'count' => (int) $r->cnt]])->all();
        $payments = DB::table('payments')->where('cash_register_session_id', $s->id)->where('status', 'completed')
            ->selectRaw("method, direction, SUM(amount) AS total")->groupBy('method', 'direction')->get();

        return ['by_type' => $by, 'payments' => $payments, 'expected_cash' => $s->expected_cash, 'opening_cash' => $s->opening_cash];
    }

    public function close(CashRegisterSession $s, string $counted, ?array $denominations, ?string $notes): CashRegisterSession
    {
        return DB::transaction(function () use ($s, $counted, $denominations, $notes) {
            $s = CashRegisterSession::whereKey($s->id)->lockForUpdate()->firstOrFail();
            if ($s->status !== 'open') {
                throw ValidationException::withMessages(['status' => 'Register is not open.']);
            }
            if ((int) $s->opened_by !== $this->ctx->userId()) {
                throw ValidationException::withMessages(['status' => 'Only the cashier who opened this register can close it.']);
            }
            $diff = Dec::money(Dec::sub($counted, $s->expected_cash));
            $s->forceFill([
                'counted_cash' => Dec::money($counted), 'difference' => $diff, 'denominations' => $denominations,
                'closed_by' => $this->ctx->userId(), 'closed_at' => now(), 'notes' => trim(($s->notes ? $s->notes."\n" : '').($notes ?? '')) ?: null,
                'status' => Dec::isZero($diff) ? 'closed' : 'closing_pending',
            ])->save();

            if (! Dec::isZero($diff)) {
                app(ApprovalService::class)->request('register_close', "Cash difference ₹{$diff} on register closing", $notes ?: 'Cash count does not match expected cash.',
                    ['session_id' => $s->id, 'expected' => $s->expected_cash, 'counted' => $s->counted_cash, 'difference' => $diff],
                    $s, Dec::abs($diff));
            }
            $this->audit->log('cash_register.closed', $s, null, ['expected' => $s->expected_cash, 'counted' => $s->counted_cash, 'difference' => $diff]);

            return $s;
        });
    }

    /** Called by approval handler. */
    public function approveClose(CashRegisterSession $s, int $approverId): void
    {
        $s = CashRegisterSession::whereKey($s->id)->lockForUpdate()->firstOrFail();
        if ($s->status !== 'closing_pending') {
            throw ValidationException::withMessages(['status' => 'Register is not awaiting approval.']);
        }
        $s->forceFill(['status' => 'closed', 'approved_by' => $approverId])->save();
        if (! Dec::isZero($s->difference)) {
            // Shortage = expense, excess = negative expense.
            app(JournalService::class)->post("Cash difference register session #{$s->id}", 'cash_register_session', $s->id, [
                ['6100', Dec::neg($s->difference), '0'],
                ['1000', '0', Dec::neg($s->difference)],
            ], (int) $s->location_id);
        }
    }

    /** Rejecting a closing re-opens the session so the cashier can recount. */
    public function rejectClose(CashRegisterSession $s): void
    {
        CashRegisterSession::whereKey($s->id)->where('status', 'closing_pending')
            ->update(['status' => 'open', 'counted_cash' => null, 'difference' => null, 'closed_by' => null, 'closed_at' => null]);
    }
}
