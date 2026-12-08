<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Models\CashRegister;
use App\Models\CashRegisterSession;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Payment;
use App\Services\Audit\AuditService;
use App\Services\Finance\CashRegisterService;
use App\Services\Finance\JournalService;
use App\Services\Finance\PaymentService;
use App\Services\Support\IdempotencyService;
use App\Services\Support\NumberService;
use App\Support\Decimal\Dec;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class FinanceController extends ApiController
{
    public function __construct(
        private CashRegisterService $registers, private PaymentService $payments, private JournalService $journal,
        private NumberService $numbers, private AuditService $audit, private IdempotencyService $idem,
    ) {}

    // ================================================================ cash register

    public function registers(): JsonResponse
    {
        $this->authorizePerm('cash_register.use', 'cash_register.view_all');
        $regs = CashRegister::atCurrentLocation()->where('is_active', true)->orderBy('name')->get();
        $open = CashRegisterSession::atCurrentLocation()->where('status', '<>', 'closed')->with('opener:id,name')->get()->keyBy('cash_register_id');

        return $this->ok([
            'registers' => $regs->map(fn ($r) => $r->only(['id', 'name']) + ['session' => isset($open[$r->id]) ? $open[$r->id]->only(['id', 'status', 'opened_at']) + ['opened_by' => $open[$r->id]->opener?->name] : null]),
            'my_session' => ($s = $this->registers->currentSession()) ? $s->toArray() + ['summary' => $this->registers->summary($s)] : null,
        ]);
    }

    public function storeRegister(Request $r): JsonResponse
    {
        $this->authorizePerm('locations.manage', 'cash_register.approve');
        $d = $r->validate(['name' => ['required', 'string', 'max:60']]);

        return $this->ok(CashRegister::create($d + ['is_active' => true]), 201);
    }

    public function openRegister(Request $r): JsonResponse
    {
        $this->authorizePerm('cash_register.use');
        $d = $r->validate(['cash_register_id' => ['required', 'integer'], 'opening_cash' => ['required', 'numeric', 'min:0'], 'notes' => ['nullable', 'string', 'max:300']]);

        return $this->ok($this->registers->open($d['cash_register_id'], (string) $d['opening_cash'], $d['notes'] ?? null), 201);
    }

    /** Cash in / out not linked to a bill (petty payout, bank deposit, float top-up). */
    public function cashMovement(Request $r): JsonResponse
    {
        $this->authorizePerm('cash_register.use');
        $d = $r->validate(['type' => ['required', Rule::in(['receipt', 'payout'])], 'amount' => ['required', 'numeric', 'gt:0'], 'notes' => ['required', 'string', 'max:300']]);

        return $this->idem->run($r, 'cash.movement', function () use ($d) {
            DB::transaction(function () use ($d) {
                $s = $this->registers->requireSession();
                $amt = Dec::money($d['amount']);
                $this->registers->move($s, $d['type'], $d['type'] === 'payout' ? Dec::neg($amt) : $amt, null, null, $d['notes']);
                // Cash moved to/from bank.
                $this->journal->post('Register '.$d['type'].': '.$d['notes'], 'cash_register_session', $s->id,
                    $d['type'] === 'payout' ? [['1010', $amt, '0'], ['1000', '0', $amt]] : [['1000', $amt, '0'], ['1010', '0', $amt]]);
                $this->audit->log('cash_register.'.$d['type'], $s, null, ['amount' => $amt], $d['notes']);
            });

            return response()->json(['message' => 'Recorded.']);
        });
    }

    public function closeRegister(Request $r): JsonResponse
    {
        $this->authorizePerm('cash_register.use');
        $d = $r->validate(['counted_cash' => ['required', 'numeric', 'min:0'], 'denominations' => ['nullable', 'array'], 'notes' => ['nullable', 'string', 'max:500']]);
        $s = $this->registers->currentSession();
        if (! $s) {
            abort(422, 'You have no open register.');
        }
        $s = $this->registers->close($s, (string) $d['counted_cash'], $d['denominations'] ?? null, $d['notes'] ?? null);

        return response()->json(['data' => $s, 'message' => $s->status === 'closed' ? 'Register closed. Cash matches.' : "Cash difference ₹{$s->difference} sent for manager approval."]);
    }

    public function sessions(Request $r): JsonResponse
    {
        $this->authorizePerm('cash_register.use', 'cash_register.view_all');
        [$from, $to] = $this->dateRange($r);
        $q = CashRegisterSession::with(['register:id,name', 'opener:id,name', 'closer:id,name'])
            ->forLocations($this->locationFilter($r) ?? [$this->ctx()->requireLocation()])->whereBetween('opened_at', [$from, $to])
            ->when(! $this->can('cash_register.view_all'), fn ($q) => $q->where('opened_by', $r->user()->id));

        return $this->page($q, $r, null, ['id', 'opened_at'], '-id');
    }

    public function sessionDetail(CashRegisterSession $session): JsonResponse
    {
        $this->authorizePerm('cash_register.use', 'cash_register.view_all');
        if (! $this->can('cash_register.view_all') && (int) $session->opened_by !== request()->user()->id) {
            abort(403);
        }

        return $this->ok($session->load(['register:id,name', 'opener:id,name', 'closer:id,name', 'movements.creator:id,name'])->toArray() + ['summary' => $this->registers->summary($session)]);
    }

    // ================================================================ payments

    public function payments(Request $r): JsonResponse
    {
        $this->authorizePerm('payments.view');
        [$from, $to] = $this->dateRange($r);
        $q = Payment::with(['customer:id,name', 'supplier:id,name', 'creator:id,name'])
            ->forLocations($this->locationFilter($r) ?? [$this->ctx()->requireLocation()])->whereBetween('paid_at', [$from, $to])
            ->when($r->query('method'), fn ($q, $v) => $q->where('method', $v))
            ->when($r->query('direction'), fn ($q, $v) => $q->where('direction', $v))
            ->when($r->query('purpose'), fn ($q, $v) => $q->where('purpose', $v))
            ->when($r->query('q'), fn ($q, $s) => $q->where(fn ($q) => $q->where('payment_number', 'ilike', "%{$s}%")->orWhere('reference_no', 'ilike', "%{$s}%")));

        return $this->page($q, $r, null, ['id', 'paid_at', 'amount'], '-id');
    }

    // ================================================================ expenses

    public function expenseCategories(): JsonResponse
    {
        $this->authorizePerm('expenses.view', 'expenses.manage');

        return $this->ok(ExpenseCategory::orderBy('name')->get());
    }

    public function storeExpenseCategory(Request $r): JsonResponse
    {
        $this->authorizePerm('expenses.manage');
        $d = $r->validate(['name' => ['required', 'string', 'max:80', Rule::unique('expense_categories')->where('tenant_id', $this->ctx()->tenantId())]]);

        return $this->ok(ExpenseCategory::create($d + ['is_active' => true]), 201);
    }

    public function expenses(Request $r): JsonResponse
    {
        $this->authorizePerm('expenses.view', 'expenses.manage');
        [$from, $to] = $this->dateRange($r);
        $q = Expense::with(['category:id,name', 'creator:id,name'])
            ->forLocations($this->locationFilter($r) ?? [$this->ctx()->requireLocation()])
            ->whereBetween('expense_date', [$from->setTimezone('Asia/Kolkata')->toDateString(), $to->setTimezone('Asia/Kolkata')->toDateString()])
            ->when($r->query('expense_category_id'), fn ($q, $v) => $q->where('expense_category_id', $v));

        return $this->page($q, $r, null, ['id', 'expense_date', 'amount'], '-expense_date');
    }

    public function storeExpense(Request $r): JsonResponse
    {
        $this->authorizePerm('expenses.manage');
        $d = $r->validate([
            'expense_category_id' => ['required', Rule::exists('expense_categories', 'id')->where('tenant_id', $this->ctx()->tenantId())],
            'expense_date' => ['required', 'date', 'before_or_equal:today'], 'amount' => ['required', 'numeric', 'gt:0'],
            'tax_amount' => ['nullable', 'numeric', 'min:0'], 'payment_method' => ['required', Rule::in(['cash', 'card', 'upi', 'bank', 'cheque'])],
            'reference_no' => ['nullable', 'string', 'max:80'], 'description' => ['nullable', 'string', 'max:500'],
        ]);

        return $this->idem->run($r, 'expenses.store', function () use ($d) {
            $e = DB::transaction(function () use ($d) {
                $total = Dec::money(Dec::add($d['amount'], $d['tax_amount'] ?? '0'));
                $p = $this->payments->record(['direction' => 'out', 'purpose' => 'expense', 'method' => $d['payment_method'], 'amount' => $total,
                    'reference_no' => $d['reference_no'] ?? ($d['payment_method'] === 'cash' ? null : 'EXP'), 'notes' => $d['description'] ?? null]);
                $e = Expense::create($d + ['expense_number' => $this->numbers->next('expense'), 'tax_amount' => $d['tax_amount'] ?? '0', 'status' => 'posted',
                    'payment_id' => $p->id, 'created_by' => $this->ctx()->userId()]);
                $p->forceFill(['reference_type' => 'expense', 'reference_id' => $e->id])->save();
                $this->journal->post("Expense {$e->expense_number}", 'expense', $e->id, [
                    ['6000', $e->amount, '0'], ['1300', $e->tax_amount, '0'], [JournalService::METHOD_ACCOUNT[$p->method], '0', $total],
                ]);
                $this->audit->log('expense.created', $e, null, ['amount' => $total]);

                return $e;
            });

            return response()->json(['data' => $e, 'message' => "Expense {$e->expense_number} recorded."], 201);
        });
    }

    /** Reverse an expense (never delete). */
    public function reverseExpense(Request $r, Expense $expense): JsonResponse
    {
        $this->authorizePerm('expenses.manage');
        $d = $r->validate(['reason' => ['required', 'string', 'max:300']]);
        if ($expense->status !== 'posted') {
            abort(422, 'Already reversed.');
        }
        DB::transaction(function () use ($expense, $d) {
            $orig = Payment::findOrFail($expense->payment_id);
            $p = $this->payments->record(['direction' => 'in', 'purpose' => 'receipt', 'method' => $orig->method, 'amount' => $orig->amount,
                'reference_no' => $orig->reference_no ?? 'REV', 'reference_type' => 'expense', 'reference_id' => $expense->id, 'notes' => 'Reversal: '.$d['reason']]);
            $p->forceFill(['reversal_of_id' => $orig->id])->save();
            $orig->forceFill(['status' => 'reversed'])->save();
            $this->journal->post("Reversal {$expense->expense_number}", 'expense', $expense->id, [
                ['6000', '0', $expense->amount], ['1300', '0', $expense->tax_amount], [JournalService::METHOD_ACCOUNT[$orig->method], $orig->amount, '0'],
            ]);
            $expense->forceFill(['status' => 'reversed'])->save();
            $this->audit->log('expense.reversed', $expense, null, null, $d['reason']);
        });

        return response()->json(['message' => 'Expense reversed.']);
    }
}
