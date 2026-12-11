<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Models\ChitEnrollment;
use App\Models\ChitInstallment;
use App\Models\ChitScheme;
use App\Models\Customer;
use App\Services\Audit\AuditService;
use App\Services\Chit\ChitService;
use App\Services\Support\IdempotencyService;
use App\Support\Decimal\Dec;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ChitController extends ApiController
{
    public function __construct(private ChitService $chits, private AuditService $audit, private IdempotencyService $idem) {}

    // ================================================================ scheme plans

    public function schemes(Request $r): JsonResponse
    {
        $this->authorizePerm('chit.view', 'chit.manage', 'sales.create');
        $q = ChitScheme::with('purity:id,label')->withCount(['enrollments as active_members' => fn ($q) => $q->whereIn('status', ['active', 'matured'])])
            ->when($r->boolean('active'), fn ($q) => $q->where('is_active', true))
            ->orderByDesc('is_active')->orderBy('name');

        return $this->ok($q->get());
    }

    public function saveScheme(Request $r, ?int $id = null): JsonResponse
    {
        $this->authorizePerm('chit.manage');
        $scheme = $id ? ChitScheme::findOrFail($id) : new ChitScheme();
        $tid = $this->ctx()->tenantId();
        $d = $r->validate([
            'code' => ['required', 'alpha_dash', 'max:30', Rule::unique('chit_schemes')->where('tenant_id', $tid)->ignore($scheme->id)],
            'name' => ['required', 'string', 'max:120'],
            'scheme_type' => ['required', Rule::in(['amount', 'weight'])],
            'installment_amount' => ['required', 'numeric', 'gt:0', 'max:10000000'],
            'duration_months' => ['required', 'integer', 'min:1', 'max:120'],
            'bonus_type' => ['required', Rule::in(['none', 'installments', 'fixed', 'percent'])],
            'bonus_value' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'purity_id' => ['nullable', 'required_if:scheme_type,weight', 'integer', Rule::exists('purities', 'id')->where('tenant_id', $tid)],
            'allow_early_redemption' => ['boolean'],
            'description' => ['nullable', 'string', 'max:1000'],
            'terms' => ['nullable', 'string', 'max:4000'],
            'is_active' => ['boolean'],
        ]);
        if ($d['bonus_type'] === 'percent' && Dec::gt($d['bonus_value'] ?? '0', '100')) {
            abort(422, 'Bonus percent cannot be more than 100.');
        }
        $d['bonus_value'] = $d['bonus_type'] === 'none' ? '0' : ($d['bonus_value'] ?? '0');
        if ($d['scheme_type'] === 'amount') {
            $d['purity_id'] = null;
        }
        // Running memberships keep their own copy of the terms; editing only affects new enrolments.
        $old = $scheme->exists ? $scheme->toArray() : null;
        $scheme->fill($d)->save();
        $this->audit->log($id ? 'chit.scheme_updated' : 'chit.scheme_created', $scheme, $old, $scheme->toArray());

        return $this->ok($scheme->load('purity:id,label'), $id ? 200 : 201);
    }

    // ================================================================ memberships

    private function present(ChitEnrollment $e, bool $withValue = true): array
    {
        $a = $e->toArray();
        $a['customer'] = $e->customer ? ['id' => $e->customer->id, 'name' => $e->customer->name, 'mobile' => $this->maskMobile($e->customer->mobile)] : null;
        $a += $this->chits->dueInfo($e);
        if ($withValue) {
            $a['valuation'] = $this->chits->valuation($e);
        }

        return $a;
    }

    public function summary(): JsonResponse
    {
        $this->authorizePerm('chit.view');
        $monthStart = now('Asia/Kolkata')->startOfMonth()->utc();
        $base = ChitEnrollment::query();

        return $this->ok([
            'active' => (clone $base)->where('status', 'active')->count(),
            'matured' => (clone $base)->where('status', 'matured')->count(),
            'deposits' => Dec::money((clone $base)->whereIn('status', ['active', 'matured'])->sum('total_paid')),
            'collected_this_month' => Dec::money(ChitInstallment::where('status', 'paid')->where('paid_at', '>=', $monthStart)->sum('amount')),
            'maturing_30d' => (clone $base)->where('status', 'active')->whereBetween('maturity_date', [now()->toDateString(), now()->addDays(30)->toDateString()])->count(),
        ]);
    }

    public function index(Request $r): JsonResponse
    {
        $this->authorizePerm('chit.view', 'sales.create');
        // POS looks up a customer's memberships across all branches (they can redeem anywhere).
        $q = ($r->query('customer_id') ? ChitEnrollment::withoutGlobalScope('location') : ChitEnrollment::query())->with(['customer:id,name,mobile', 'scheme:id,code,name', 'purity:id,label'])
            ->when($r->query('status'), fn ($q, $v) => $q->whereIn('status', explode(',', $v)))
            ->when($r->query('customer_id'), fn ($q, $v) => $q->where('customer_id', $v))
            ->when($r->query('chit_scheme_id'), fn ($q, $v) => $q->where('chit_scheme_id', $v))
            ->when($r->query('q'), fn ($q, $s) => $q->where(fn ($q) => $q->where('enrollment_number', 'ilike', "%{$s}%")
                ->orWhereHas('customer', fn ($c) => $c->where('name', 'ilike', "%{$s}%")->orWhere('mobile', 'like', "%{$s}%"))));

        return $this->page($q, $r, fn (ChitEnrollment $e) => $this->present($e), ['id', 'start_date', 'maturity_date', 'total_paid'], '-id');
    }

    public function show(ChitEnrollment $chit): JsonResponse
    {
        $this->authorizePerm('chit.view');
        $chit->load(['customer', 'scheme', 'purity:id,label', 'sale:id,invoice_number', 'creator:id,name', 'installments' => fn ($q) => $q->orderBy('installment_no')->with('creator:id,name')]);

        return $this->ok($this->present($chit) + ['installments' => $chit->installments]);
    }

    public function enroll(Request $r): JsonResponse
    {
        $this->authorizePerm('chit.enroll');
        $tid = $this->ctx()->tenantId();
        $d = $r->validate([
            'chit_scheme_id' => ['required', 'integer', Rule::exists('chit_schemes', 'id')->where('tenant_id', $tid)],
            'customer_id' => ['required', 'integer', Rule::exists('customers', 'id')->where('tenant_id', $tid)->whereNull('deleted_at')],
            'start_date' => ['nullable', 'date', 'after_or_equal:-31 days', 'before_or_equal:+31 days'],
            'nominee' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:500'],
            'payments' => ['nullable', 'array', 'max:5'],
            'payments.*.method' => ['required', Rule::in(['cash', 'card', 'upi', 'bank', 'cheque'])],
            'payments.*.amount' => ['required', 'numeric', 'gt:0'],
            'payments.*.reference_no' => ['nullable', 'string', 'max:80'],
        ]);
        if (! empty($d['payments'])) {
            $this->authorizePerm('chit.collect');
        }

        return $this->idem->run($r, 'chits.enroll', function () use ($d, $r) {
            $e = $this->chits->enroll(ChitScheme::findOrFail($d['chit_scheme_id']), Customer::findOrFail($d['customer_id']), $d, $r->user());

            return response()->json(['data' => $this->present($e->load(['customer', 'scheme'])), 'message' => "Enrolled – membership {$e->enrollment_number}."], 201);
        });
    }

    public function collect(Request $r, ChitEnrollment $chit): JsonResponse
    {
        $this->authorizePerm('chit.collect');
        $d = $r->validate([
            'months' => ['required', 'integer', 'min:1', 'max:120'],
            'payments' => ['required', 'array', 'min:1', 'max:5'],
            'payments.*.method' => ['required', Rule::in(['cash', 'card', 'upi', 'bank', 'cheque'])],
            'payments.*.amount' => ['required', 'numeric', 'gt:0'],
            'payments.*.reference_no' => ['nullable', 'string', 'max:80'],
        ]);

        return $this->idem->run($r, 'chits.collect.'.$chit->id, function () use ($chit, $d, $r) {
            $res = $this->chits->collect($chit, (int) $d['months'], $d['payments'], $r->user());

            return response()->json(['data' => ['receipt_number' => $res['receipt_number'], 'amount' => $res['amount'], 'months' => $res['months']],
                'message' => "₹{$res['amount']} received – receipt {$res['receipt_number']}."], 201);
        });
    }

    public function close(Request $r, ChitEnrollment $chit): JsonResponse
    {
        $this->authorizePerm('chit.close');
        $d = $r->validate([
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'closure_charge' => ['nullable', 'numeric', 'min:0'],
            'method' => ['nullable', Rule::in(['cash', 'card', 'upi', 'bank', 'cheque'])],
            'reference_no' => ['nullable', 'string', 'max:80'],
        ]);
        $e = DB::transaction(fn () => $this->chits->close($chit, $d, $r->user()));

        return response()->json(['data' => $e, 'message' => $e->status === 'cancelled' ? 'Membership cancelled.' : "Membership closed – ₹{$e->refund_amount} refunded."]);
    }
}
