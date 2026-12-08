<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Models\Customer;
use App\Models\CustomerLedger;
use App\Models\ExchangeTransaction;
use App\Models\Sale;
use App\Models\Supplier;
use App\Models\SupplierLedger;
use App\Services\Audit\AuditService;
use App\Services\Finance\JournalService;
use App\Services\Finance\LedgerService;
use App\Services\Finance\PaymentService;
use App\Services\Support\IdempotencyService;
use App\Support\Decimal\Dec;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PartyController extends ApiController
{
    public function __construct(
        private AuditService $audit, private LedgerService $ledger, private PaymentService $payments,
        private JournalService $journal, private IdempotencyService $idem,
    ) {}

    private function presentCustomer(Customer $c): array
    {
        $a = $c->only(['id', 'code', 'name', 'mobile', 'email', 'address', 'city', 'state_code', 'gstin', 'pan', 'customer_type', 'opening_balance',
            'credit_limit', 'balance', 'advance_balance', 'loyalty_points', 'is_walk_in', 'notes', 'id_proof_type', 'id_proof_number', 'created_at']);
        $a['mobile'] = $this->maskMobile($c->mobile);
        if (! $this->can('customers.view_sensitive')) {
            $a['id_proof_number'] = $c->id_proof_number ? '••••'.substr($c->id_proof_number, -4) : null;
            $a['pan'] = $c->pan ? substr($c->pan, 0, 2).'••••'.substr($c->pan, -2) : null;
        }

        return $a;
    }

    // ================================================================ customers

    public function customers(Request $r): JsonResponse
    {
        $this->authorizePerm('customers.view', 'customers.manage', 'sales.create');
        $q = Customer::query()->where('is_walk_in', false)
            ->when($r->query('q'), function ($q, $s) {
                $s = trim($s);
                $digits = preg_replace('/\D/', '', $s);
                $q->where(fn ($q) => $q->where('name', 'ilike', "%{$s}%")->when(strlen($digits) >= 3, fn ($q) => $q->orWhere('mobile', 'like', "%{$digits}%"))->orWhere('gstin', strtoupper($s)));
            })
            ->when($r->query('outstanding') === '1', fn ($q) => $q->where('balance', '>', 0))
            ->when($r->query('advance') === '1', fn ($q) => $q->where('advance_balance', '>', 0));

        return $this->page($q, $r, fn ($c) => $this->presentCustomer($c), ['id', 'name', 'balance', 'created_at'], 'name');
    }

    public function walkIn(): JsonResponse
    {
        $this->authorizePerm('sales.create', 'sales.quick_sale');

        return $this->ok($this->presentCustomer(app(\App\Services\Sales\SaleService::class)->walkInCustomer()));
    }

    private function customerRules(?Customer $c = null): array
    {
        $tid = $this->ctx()->tenantId();

        return [
            'name' => ['required', 'string', 'max:160'],
            'mobile' => ['nullable', 'regex:/^[6-9]\d{9}$/', Rule::unique('customers')->where('tenant_id', $tid)->whereNull('deleted_at')->ignore($c?->id)],
            'email' => ['nullable', 'email', 'max:160'],
            'address' => ['nullable', 'string', 'max:500'],
            'city' => ['nullable', 'string', 'max:80'],
            'state_code' => ['nullable', 'digits:2'],
            'gstin' => ['nullable', 'regex:/^\d{2}[A-Z]{5}\d{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/'],
            'pan' => ['nullable', 'regex:/^[A-Z]{5}\d{4}[A-Z]$/'],
            'id_proof_type' => ['nullable', 'string', 'max:30'],
            'id_proof_number' => ['nullable', 'string', 'max:40'],
            'customer_type' => ['nullable', Rule::in(['retail', 'wholesale', 'business'])],
            'credit_limit' => ['nullable', 'numeric', 'min:0'],
            'opening_balance' => [$c ? 'prohibited' : 'nullable', 'numeric'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function storeCustomer(Request $r): JsonResponse
    {
        $this->authorizePerm('customers.manage');
        $r->merge(['gstin' => $r->gstin ? strtoupper($r->gstin) : null, 'pan' => $r->pan ? strtoupper($r->pan) : null]);
        $d = $r->validate($this->customerRules());
        if (! empty($d['gstin']) && empty($d['state_code'])) {
            $d['state_code'] = substr($d['gstin'], 0, 2);
        }
        $c = DB::transaction(function () use ($d) {
            $opening = Dec::money($d['opening_balance'] ?? '0');
            unset($d['opening_balance']);
            $c = Customer::create($d + ['customer_type' => 'retail', 'credit_limit' => $d['credit_limit'] ?? '0', 'opening_balance' => $opening]);
            if (! Dec::isZero($opening)) {
                $this->ledger->customer($c->id, 'opening', Dec::max($opening, '0'), Dec::max(Dec::neg($opening), '0'), null, null, 'Opening balance');
            }

            return $c;
        });
        $this->audit->log('customer.created', $c, null, ['name' => $c->name]);

        return $this->ok($this->presentCustomer($c), 201);
    }

    public function updateCustomer(Request $r, Customer $customer): JsonResponse
    {
        $this->authorizePerm('customers.manage');
        if ($customer->is_walk_in) {
            abort(422, 'The walk-in customer cannot be edited.');
        }
        $r->merge(['gstin' => $r->gstin ? strtoupper($r->gstin) : null, 'pan' => $r->pan ? strtoupper($r->pan) : null]);
        $d = $r->validate($this->customerRules($customer));
        $old = $customer->toArray();
        $customer->fill($d)->save();
        $this->audit->log('customer.updated', $customer, $old, $customer->toArray());

        return $this->ok($this->presentCustomer($customer));
    }

    /** Duplicate detection while typing (name + mobile). */
    public function duplicates(Request $r): JsonResponse
    {
        $this->authorizePerm('customers.manage', 'sales.create');
        $mobile = preg_replace('/\D/', '', (string) $r->query('mobile'));
        $name = trim((string) $r->query('name'));
        $rows = Customer::where('is_walk_in', false)->where(function ($q) use ($mobile, $name) {
            if (strlen($mobile) >= 10) {
                $q->orWhere('mobile', $mobile);
            }
            if (strlen($name) >= 3) {
                $q->orWhereRaw('similarity(name, ?) > 0.5', [$name]);
            }
        })->limit(5)->get();

        return $this->ok($rows->map(fn ($c) => $this->presentCustomer($c)));
    }

    public function showCustomer(Customer $customer): JsonResponse
    {
        $this->authorizePerm('customers.view', 'customers.manage');
        $sales = Sale::withoutGlobalScope('location')->whereIn('location_id', $this->ctx()->allowedLocationIds() ?: [0])
            ->where('customer_id', $customer->id)->whereNotNull('invoice_number')
            ->latest('finalized_at')->limit(50)->get(['id', 'invoice_number', 'status', 'invoice_total', 'balance_due', 'finalized_at', 'total_net_weight']);
        $exchanges = ExchangeTransaction::where('customer_id', $customer->id)->latest('id')->limit(30)->get(['id', 'exchange_number', 'status', 'credit_amount', 'total_net_weight', 'created_at']);
        $stats = Sale::where('customer_id', $customer->id)->whereIn('status', ['finalized', 'partially_returned'])
            ->selectRaw('COUNT(*) AS invoices, COALESCE(SUM(invoice_total),0) AS total, MAX(finalized_at) AS last_visit')->first();

        return $this->ok($this->presentCustomer($customer) + ['sales' => $sales, 'exchanges' => $exchanges, 'stats' => $stats]);
    }

    public function customerLedger(Request $r, Customer $customer): JsonResponse
    {
        $this->authorizePerm('customers.view', 'customers.manage');
        [$from, $to] = $this->dateRange($r);
        $q = CustomerLedger::where('customer_id', $customer->id)->whereBetween('created_at', [$from, $to])->orderBy('id');
        $opening = CustomerLedger::where('customer_id', $customer->id)->where('created_at', '<', $from)->orderByDesc('id')->value('balance_after') ?? '0.00';
        $rows = $q->get();

        return $this->ok([
            'customer' => $this->presentCustomer($customer), 'opening_balance' => $opening, 'rows' => $rows,
            'closing_balance' => $rows->last()?->balance_after ?? $opening,
            'total_debit' => Dec::money($rows->reduce(fn ($c, $x) => Dec::add($c, $x->debit), '0')),
            'total_credit' => Dec::money($rows->reduce(fn ($c, $x) => Dec::add($c, $x->credit), '0')),
        ]);
    }

    /** Advance receipt (customer deposit) – idempotent. */
    public function receiveAdvance(Request $r, Customer $customer): JsonResponse
    {
        $this->authorizePerm('payments.collect');
        $d = $r->validate(['method' => ['required', Rule::in(['cash', 'card', 'upi', 'bank', 'cheque'])], 'amount' => ['required', 'numeric', 'gt:0'],
            'reference_no' => ['nullable', 'string', 'max:80'], 'notes' => ['nullable', 'string', 'max:300']]);
        if ($customer->is_walk_in) {
            abort(422, 'Select a registered customer.');
        }
        $this->payments->validateTenders([$d]);

        return $this->idem->run($r, 'customers.advance.'.$customer->id, function () use ($customer, $d) {
            $p = DB::transaction(function () use ($customer, $d) {
                $p = $this->payments->record(['direction' => 'in', 'purpose' => 'advance', 'method' => $d['method'], 'amount' => $d['amount'],
                    'reference_no' => $d['reference_no'] ?? null, 'customer_id' => $customer->id, 'notes' => $d['notes'] ?? null]);
                $this->ledger->customerAdvance($customer->id, $p->amount, 'payment', $p->id, 'Advance received '.$p->payment_number);
                $this->journal->post("Customer advance {$p->payment_number}", 'payment', $p->id, [
                    [JournalService::METHOD_ACCOUNT[$p->method], $p->amount, '0'], ['2100', '0', $p->amount],
                ]);
                $this->audit->log('customer.advance_received', $customer, null, ['amount' => $p->amount, 'method' => $p->method]);

                return $p;
            });

            return response()->json(['data' => $p, 'message' => "Advance ₹{$p->amount} received ({$p->payment_number})."], 201);
        });
    }

    // ================================================================ suppliers

    public function suppliers(Request $r): JsonResponse
    {
        $this->authorizePerm('suppliers.view', 'suppliers.manage', 'purchases.view');
        $q = Supplier::query()
            ->when($r->query('q'), fn ($q, $s) => $q->where(fn ($q) => $q->where('name', 'ilike', "%{$s}%")->orWhere('mobile', 'like', "%{$s}%")->orWhere('gstin', strtoupper($s))))
            ->when($r->query('outstanding') === '1', fn ($q) => $q->where('balance', '>', 0));

        return $this->page($q, $r, null, ['id', 'name', 'balance'], 'name');
    }

    private function supplierRules(?Supplier $s = null): array
    {
        $tid = $this->ctx()->tenantId();

        return [
            'name' => ['required', 'string', 'max:160'],
            'contact_person' => ['nullable', 'string', 'max:120'],
            'mobile' => ['nullable', 'regex:/^[6-9]\d{9}$/'],
            'email' => ['nullable', 'email', 'max:160'],
            'address' => ['nullable', 'string', 'max:500'],
            'state_code' => ['nullable', 'digits:2'],
            'gstin' => ['nullable', 'regex:/^\d{2}[A-Z]{5}\d{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/', Rule::unique('suppliers')->where('tenant_id', $tid)->whereNull('deleted_at')->ignore($s?->id)],
            'pan' => ['nullable', 'regex:/^[A-Z]{5}\d{4}[A-Z]$/'],
            'opening_balance' => [$s ? 'prohibited' : 'nullable', 'numeric'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'is_active' => ['boolean'],
        ];
    }

    public function storeSupplier(Request $r): JsonResponse
    {
        $this->authorizePerm('suppliers.manage');
        $r->merge(['gstin' => $r->gstin ? strtoupper($r->gstin) : null, 'pan' => $r->pan ? strtoupper($r->pan) : null]);
        $d = $r->validate($this->supplierRules());
        if (! empty($d['gstin']) && empty($d['state_code'])) {
            $d['state_code'] = substr($d['gstin'], 0, 2);
        }
        $s = DB::transaction(function () use ($d) {
            $opening = Dec::money($d['opening_balance'] ?? '0');
            unset($d['opening_balance']);
            $s = Supplier::create($d + ['opening_balance' => $opening]);
            if (! Dec::isZero($opening)) {
                $this->ledger->supplier($s->id, 'opening', Dec::max(Dec::neg($opening), '0'), Dec::max($opening, '0'), null, null, 'Opening balance');
            }

            return $s;
        });
        $this->audit->log('supplier.created', $s, null, ['name' => $s->name]);

        return $this->ok($s, 201);
    }

    public function updateSupplier(Request $r, Supplier $supplier): JsonResponse
    {
        $this->authorizePerm('suppliers.manage');
        $r->merge(['gstin' => $r->gstin ? strtoupper($r->gstin) : null, 'pan' => $r->pan ? strtoupper($r->pan) : null]);
        $d = $r->validate($this->supplierRules($supplier));
        $old = $supplier->toArray();
        $supplier->fill($d)->save();
        $this->audit->log('supplier.updated', $supplier, $old, $supplier->toArray());

        return $this->ok($supplier);
    }

    public function showSupplier(Supplier $supplier): JsonResponse
    {
        $this->authorizePerm('suppliers.view', 'suppliers.manage');

        return $this->ok($supplier->toArray() + ['purchases' => \App\Models\Purchase::where('supplier_id', $supplier->id)->latest('id')->limit(50)
            ->get(['id', 'purchase_number', 'supplier_invoice_no', 'status', 'total_amount', 'balance_amount', 'purchase_date'])]);
    }

    public function supplierLedger(Request $r, Supplier $supplier): JsonResponse
    {
        $this->authorizePerm('suppliers.view', 'suppliers.manage');
        [$from, $to] = $this->dateRange($r);
        $rows = SupplierLedger::where('supplier_id', $supplier->id)->whereBetween('created_at', [$from, $to])->orderBy('id')->get();
        $opening = SupplierLedger::where('supplier_id', $supplier->id)->where('created_at', '<', $from)->orderByDesc('id')->value('balance_after') ?? '0.00';

        return $this->ok(['supplier' => $supplier, 'opening_balance' => $opening, 'rows' => $rows, 'closing_balance' => $rows->last()?->balance_after ?? $opening]);
    }

    /** On-account / advance payment to supplier. */
    public function paySupplier(Request $r, Supplier $supplier): JsonResponse
    {
        $this->authorizePerm('payments.supplier_pay');
        $d = $r->validate(['method' => ['required', Rule::in(['cash', 'card', 'upi', 'bank', 'cheque'])], 'amount' => ['required', 'numeric', 'gt:0'],
            'reference_no' => ['nullable', 'string', 'max:80'], 'notes' => ['nullable', 'string', 'max:300']]);
        $this->payments->validateTenders([$d]);

        return $this->idem->run($r, 'suppliers.pay.'.$supplier->id, function () use ($supplier, $d) {
            $p = DB::transaction(function () use ($supplier, $d) {
                $p = $this->payments->record(['direction' => 'out', 'purpose' => 'supplier_advance', 'method' => $d['method'], 'amount' => $d['amount'],
                    'reference_no' => $d['reference_no'] ?? null, 'supplier_id' => $supplier->id, 'notes' => $d['notes'] ?? null]);
                $this->ledger->supplier($supplier->id, 'payment', $p->amount, '0', 'payment', $p->id, 'On-account payment '.$p->payment_number);
                $this->journal->post("Supplier payment {$p->payment_number}", 'payment', $p->id, [['2000', $p->amount, '0'], [JournalService::METHOD_ACCOUNT[$p->method], '0', $p->amount]]);

                return $p;
            });

            return response()->json(['data' => $p, 'message' => 'Payment recorded.'], 201);
        });
    }
}
