<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Models\Purchase;
use App\Models\PurchaseReturn;
use App\Services\Purchases\PurchaseService;
use App\Services\Support\IdempotencyService;
use App\Support\Decimal\Dec;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PurchaseController extends ApiController
{
    public function __construct(private PurchaseService $purchases, private IdempotencyService $idem) {}

    private function rules(?Purchase $p = null): array
    {
        $tid = $this->ctx()->tenantId();
        $num = ['nullable', 'numeric', 'min:0', 'max:999999999'];

        return [
            'supplier_id' => ['required', Rule::exists('suppliers', 'id')->where('tenant_id', $tid)->whereNull('deleted_at')],
            'supplier_invoice_no' => ['nullable', 'string', 'max:60', function ($attr, $val, $fail) use ($p) {
                $dup = Purchase::withoutGlobalScope('location')->where('supplier_id', request('supplier_id'))->whereRaw('lower(supplier_invoice_no) = ?', [strtolower($val)])
                    ->where('status', '<>', 'cancelled')->when($p, fn ($q) => $q->where('id', '<>', $p->id))->exists();
                if ($dup) {
                    $fail('This supplier invoice number is already entered.');
                }
            }],
            'supplier_invoice_date' => ['nullable', 'date'],
            'purchase_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'reason' => ['nullable', 'string', 'max:500'],
            'other_expenses' => $num,
            'action' => ['nullable', Rule::in(['draft', 'order', 'finalize'])],
            'items' => ['required', 'array', 'min:1', 'max:300'],
            'items.*.product_id' => ['required', Rule::exists('products', 'id')->where('tenant_id', $tid)],
            'items.*.tag_number' => ['nullable', 'string', 'max:40', 'distinct'],
            'items.*.huid' => ['nullable', 'string', 'size:6', 'alpha_num'],
            'items.*.quantity' => ['nullable', 'numeric', 'gt:0'],
            'items.*.gross_weight' => ['required', 'numeric', 'gt:0'],
            'items.*.stone_weight' => $num, 'items.*.other_weight' => $num,
            'items.*.rate_basis' => ['nullable', Rule::in(['purity', 'fine'])],
            'items.*.rate' => ['required', 'numeric', 'gt:0'],
            'items.*.va_weight' => $num, 'items.*.making_amount' => $num, 'items.*.stone_charge' => $num,
            'items.*.tax_rate' => ['nullable', 'numeric', 'between:0,100'],
            'payments' => ['nullable', 'array'],
            'payments.*.method' => ['required', Rule::in(['cash', 'card', 'upi', 'bank', 'cheque'])],
            'payments.*.amount' => ['required', 'numeric', 'gt:0'],
            'payments.*.reference_no' => ['nullable', 'string', 'max:80'],
        ];
    }

    private function present(Purchase $p): array
    {
        $a = $p->toArray();
        if (! $this->can('products.view_cost') && ! $this->can('purchases.view')) {
            abort(403);
        }

        return $a;
    }

    public function index(Request $r): JsonResponse
    {
        $this->authorizePerm('purchases.view');
        [$from, $to] = $this->dateRange($r);
        $q = Purchase::with(['supplier:id,name', 'creator:id,name', 'location:id,name'])
            ->forLocations($this->locationFilter($r) ?? [$this->ctx()->requireLocation()])
            ->whereBetween('purchase_date', [$from->toDateString(), $to->toDateString()])
            ->when($r->query('status'), fn ($q, $v) => $q->where('status', $v))
            ->when($r->query('supplier_id'), fn ($q, $v) => $q->where('supplier_id', $v))
            ->when($r->query('due') === '1', fn ($q) => $q->where('balance_amount', '>', 0)->where('status', 'finalized'))
            ->when($r->query('q'), fn ($q, $s) => $q->where(fn ($q) => $q->where('purchase_number', 'ilike', "%{$s}%")->orWhere('supplier_invoice_no', 'ilike', "%{$s}%")));

        return $this->page($q, $r, null, ['id', 'purchase_date', 'total_amount'], '-id');
    }

    public function show(Purchase $purchase): JsonResponse
    {
        $this->authorizePerm('purchases.view');

        return $this->ok($this->present($purchase->load(['items.product:id,name,sku,stock_type', 'items.purity:id,label', 'supplier', 'creator:id,name', 'returns.items', 'location'])));
    }

    public function preview(Request $r): JsonResponse
    {
        $this->authorizePerm('purchases.create');
        $d = $r->validate($this->rules());
        $c = $this->purchases->calculate($d);
        $c['lines'] = array_map(fn ($l) => $l['calc'] + ['product_name' => $l['product']->name], $c['lines']);

        return $this->ok($c);
    }

    public function store(Request $r): JsonResponse
    {
        $this->authorizePerm('purchases.create');
        $d = $r->validate($this->rules());

        return $this->idem->run($r, 'purchases.store', function () use ($d, $r) {
            $p = $this->purchases->save($d, $r->user());
            $msg = match ($p->status) {
                'finalized' => "Purchase {$p->purchase_number} saved and stock added.",
                'pending_approval' => 'Purchase sent for approval. Stock will be added after approval.',
                'ordered' => 'Purchase order saved.', default => 'Draft saved.',
            };

            return response()->json(['data' => $p, 'message' => $msg], 201);
        });
    }

    public function update(Request $r, Purchase $purchase): JsonResponse
    {
        $this->authorizePerm('purchases.update');
        $d = $r->validate($this->rules($purchase));

        return $this->ok($this->purchases->save($d, $r->user(), $purchase));
    }

    public function cancel(Purchase $purchase): JsonResponse
    {
        $this->authorizePerm('purchases.update');

        return $this->ok($this->purchases->cancel($purchase));
    }

    public function pay(Request $r, Purchase $purchase): JsonResponse
    {
        $this->authorizePerm('payments.supplier_pay');
        $d = $r->validate(['payments' => ['required', 'array', 'min:1'], 'payments.*.method' => ['required', Rule::in(['cash', 'card', 'upi', 'bank', 'cheque'])],
            'payments.*.amount' => ['required', 'numeric', 'gt:0'], 'payments.*.reference_no' => ['nullable', 'string', 'max:80']]);
        if ($purchase->status !== 'finalized') {
            abort(422, 'Pay only finalised purchases.');
        }

        return $this->idem->run($r, 'purchases.pay.'.$purchase->id, fn () => response()->json([
            'data' => DB::transaction(fn () => $this->purchases->pay($purchase, $d['payments'])), 'message' => 'Payment recorded.',
        ]));
    }

    public function storeReturn(Request $r, Purchase $purchase): JsonResponse
    {
        $this->authorizePerm('purchases.return');
        $d = $r->validate(['reason' => ['required', 'string', 'max:500'], 'items' => ['required', 'array', 'min:1'],
            'items.*.purchase_item_id' => ['required', 'integer'], 'items.*.net_weight' => ['nullable', 'numeric', 'gt:0'], 'items.*.quantity' => ['nullable', 'numeric', 'gt:0']]);

        return $this->idem->run($r, 'purchases.return.'.$purchase->id, fn () => response()->json([
            'data' => $this->purchases->createReturn($purchase, $d['items'], $d['reason']), 'message' => 'Purchase return saved.',
        ], 201));
    }

    public function returnsIndex(Request $r): JsonResponse
    {
        $this->authorizePerm('purchases.view');
        $q = PurchaseReturn::with(['purchase:id,purchase_number', 'supplier:id,name'])->forLocations($this->locationFilter($r) ?? [$this->ctx()->requireLocation()]);

        return $this->page($q, $r, null, ['id', 'created_at'], '-id');
    }
}
