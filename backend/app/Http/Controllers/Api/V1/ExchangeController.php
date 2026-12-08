<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Models\Customer;
use App\Models\ExchangeTransaction;
use App\Models\OldMetalBatch;
use App\Services\Exchange\ExchangeService;
use App\Services\Support\IdempotencyService;
use App\Support\Decimal\Dec;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ExchangeController extends ApiController
{
    public function __construct(private ExchangeService $exchange, private IdempotencyService $idem) {}

    private function itemRules(): array
    {
        $num = ['nullable', 'numeric', 'min:0'];

        return [
            'items' => ['required', 'array', 'min:1', 'max:30'],
            'items.*.metal_id' => ['required', 'integer', Rule::exists('metals', 'id')->where('tenant_id', $this->ctx()->tenantId())],
            'items.*.purity_id' => ['nullable', 'integer'],
            'items.*.description' => ['nullable', 'string', 'max:200'],
            'items.*.declared_purity' => ['nullable', 'string', 'max:20'],
            'items.*.tested_fineness' => ['nullable', 'numeric', 'gt:0', 'max:1000'],
            'items.*.gross_weight' => ['required', 'numeric', 'gt:0', 'max:100000'],
            'items.*.stone_weight' => $num, 'items.*.other_weight' => $num,
            'items.*.deduction_type' => ['nullable', Rule::in(['none', 'percent', 'grams'])], 'items.*.deduction_value' => $num,
            'items.*.rate_basis' => ['nullable', Rule::in(['fine', 'purity'])], 'items.*.rate' => ['nullable', 'numeric', 'gt:0'],
            'items.*.testing_charge' => $num, 'items.*.melting_charge' => $num, 'items.*.other_deduction' => $num,
        ];
    }

    public function index(Request $r): JsonResponse
    {
        $this->authorizePerm('exchange.view');
        [$from, $to] = $this->dateRange($r);
        $q = ExchangeTransaction::with(['customer:id,name,mobile', 'creator:id,name', 'sale:id,invoice_number'])
            ->forLocations($this->locationFilter($r) ?? [$this->ctx()->requireLocation()])
            ->whereBetween('created_at', [$from, $to])
            ->when($r->query('status'), fn ($q, $v) => $q->where('status', $v))
            ->when($r->query('customer_id'), fn ($q, $v) => $q->where('customer_id', $v))
            ->when($r->query('available') === '1', fn ($q) => $q->where('status', 'approved'))
            ->when($r->query('q'), fn ($q, $s) => $q->where(fn ($q) => $q->where('exchange_number', 'ilike', "%{$s}%")->orWhereHas('customer', fn ($c) => $c->where('name', 'ilike', "%{$s}%"))));

        return $this->page($q, $r, function ($e) {
            $a = $e->toArray();
            $a['available_credit'] = $e->status === 'approved' ? Dec::money(Dec::sub($e->credit_amount, Dec::add($e->applied_amount, $e->payout_amount, $e->advance_amount))) : '0.00';
            if ($e->customer) {
                $a['customer']['mobile'] = $this->maskMobile($e->customer->mobile);
            }

            return $a;
        }, ['id', 'created_at', 'credit_amount'], '-id');
    }

    public function show(ExchangeTransaction $exchange): JsonResponse
    {
        $this->authorizePerm('exchange.view');

        return $this->ok($exchange->load(['items.metal:id,name,code', 'items.purity:id,label', 'customer', 'creator:id,name', 'approver:id,name', 'sale:id,invoice_number', 'location']));
    }

    public function preview(Request $r): JsonResponse
    {
        $this->authorizePerm('exchange.create');
        $d = $r->validate($this->itemRules());
        $vals = array_map(fn ($i) => $this->exchange->valueItem($i), $d['items']);
        $total = array_reduce($vals, fn ($c, $v) => Dec::add($c, $v['credit_amount']), '0');

        return $this->ok(['items' => $vals, 'credit_amount' => Dec::money($total)]);
    }

    public function store(Request $r): JsonResponse
    {
        $this->authorizePerm('exchange.create');
        $d = $r->validate($this->itemRules() + [
            'customer_id' => ['required', 'integer'],
            'mode' => ['nullable', Rule::in(['exchange', 'purchase'])],
            'id_proof_type' => ['nullable', 'string', 'max:30'],
            'id_proof_number' => ['nullable', 'string', 'max:40'],
            'remarks' => ['nullable', 'string', 'max:500'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        $customer = Customer::findOrFail($d['customer_id']);

        return $this->idem->run($r, 'exchanges.store', function () use ($customer, $d, $r) {
            $ex = $this->exchange->createStandalone($customer, $d['items'], $d, $r->user());

            return response()->json(['data' => $ex, 'message' => $ex->status === 'pending_approval'
                ? "Exchange {$ex->exchange_number} sent for approval." : "Exchange {$ex->exchange_number} approved – credit ₹{$ex->credit_amount}."], 201);
        });
    }

    /** Settle an approved standalone exchange: cash payout or customer advance. */
    public function settle(Request $r, ExchangeTransaction $exchange): JsonResponse
    {
        $d = $r->validate(['method' => ['required', Rule::in(['payout', 'advance'])], 'amount' => ['nullable', 'numeric', 'gt:0']]);
        $this->authorizePerm($d['method'] === 'payout' ? 'exchange.payout' : 'exchange.create');

        return $this->idem->run($r, 'exchanges.settle.'.$exchange->id, function () use ($exchange, $d) {
            $amt = DB::transaction(function () use ($exchange, $d) {
                $ex = ExchangeTransaction::atCurrentLocation()->whereKey($exchange->id)->lockForUpdate()->firstOrFail();
                $avail = $this->exchange->availableCredit($ex);

                return $this->exchange->settleExcess($ex, $d['method'], $d['amount'] ?? $avail, Customer::findOrFail($ex->customer_id));
            });

            return response()->json(['message' => ($d['method'] === 'payout' ? 'Paid ₹' : 'Added ₹').$amt.($d['method'] === 'payout' ? ' in cash.' : ' to customer advance.'), 'data' => $exchange->fresh()]);
        });
    }

    // ---------------------------------------------------------------- old metal stock

    public function batches(Request $r): JsonResponse
    {
        $this->authorizePerm('inventory.view', 'exchange.view');
        $q = OldMetalBatch::with(['metal:id,name,code', 'purity:id,label'])
            ->forLocations($this->locationFilter($r) ?? [$this->ctx()->requireLocation()])
            ->when($r->query('metal_id'), fn ($q, $v) => $q->where('metal_id', $v))
            ->when($r->query('status'), fn ($q, $v) => $q->where('status', $v));
        $cost = $this->can('products.view_cost');

        return $this->page($q, $r, fn ($b) => $cost ? $b->toArray() : collect($b->toArray())->except('cost_amount')->all(), ['id', 'created_at'], '-id');
    }

    public function transitionBatch(Request $r, OldMetalBatch $batch): JsonResponse
    {
        $this->authorizePerm('inventory.old_metal');
        $d = $r->validate(['status' => ['required', 'string'], 'output_fine_weight' => ['nullable', 'numeric', 'min:0'], 'notes' => ['nullable', 'string', 'max:500']]);

        return $this->ok($this->exchange->transitionBatch($batch, $d['status'], $d['output_fine_weight'] ?? null, $d['notes'] ?? null, $r->user()));
    }
}
