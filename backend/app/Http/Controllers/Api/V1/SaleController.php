<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\CheckoutRequest;
use App\Models\BusinessLocation;
use App\Models\ExchangeTransaction;
use App\Models\Payment;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\SaleReturnItem;
use App\Models\Tenant;
use App\Services\Audit\AuditService;
use App\Services\Sales\SaleReturnService;
use App\Services\Sales\SaleService;
use App\Services\Support\IdempotencyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SaleController extends ApiController
{
    public function __construct(private SaleService $sales, private SaleReturnService $returns, private AuditService $audit, private IdempotencyService $idem) {}

    private function checkCreate(Request $r): void
    {
        $quick = $r->input('sale_type') === 'quick';
        $this->authorizePerm($quick ? 'sales.quick_sale' : 'sales.create');
    }

    public function index(Request $r): JsonResponse
    {
        $this->authorizePerm('sales.view');
        [$from, $to] = $this->dateRange($r);
        $status = $r->query('status');
        $q = Sale::with(['customer:id,name,mobile', 'cashier:id,name', 'location:id,name'])
            ->forLocations($this->locationFilter($r) ?? [$this->ctx()->requireLocation()])
            ->when(in_array($status, ['held', 'quotation', 'draft'], true),
                fn ($q) => $q->where('status', $status),
                fn ($q) => $q->whereNotNull('invoice_number')->whereBetween('finalized_at', [$from, $to])->when($status, fn ($q, $s) => $q->where('status', $s)))
            ->when($r->query('sale_type'), fn ($q, $v) => $q->where('sale_type', $v))
            ->when($r->query('customer_id'), fn ($q, $v) => $q->where('customer_id', $v))
            ->when($r->query('cashier_id'), fn ($q, $v) => $q->where('created_by', $v))
            ->when($r->query('due') === '1', fn ($q) => $q->where('balance_due', '>', 0))
            ->when($r->query('q'), fn ($q, $s) => $q->where(fn ($q) => $q->where('invoice_number', 'ilike', "%{$s}%")->orWhere('quotation_number', 'ilike', "%{$s}%")
                ->orWhereHas('customer', fn ($c) => $c->where('name', 'ilike', "%{$s}%")->orWhere('mobile', 'like', "%{$s}%"))));
        $profit = $this->can('reports.profit');

        return $this->page($q, $r, function (Sale $s) use ($profit) {
            $a = $s->only(['id', 'invoice_number', 'quotation_number', 'sale_type', 'status', 'customer_id', 'total_net_weight', 'taxable_amount', 'tax_amount',
                'discount_amount', 'invoice_total', 'exchange_credit', 'paid_amount', 'balance_due', 'returned_amount', 'finalized_at', 'created_at', 'valid_until']);
            $a['customer'] = $s->customer ? ['id' => $s->customer->id, 'name' => $s->customer->name, 'mobile' => $this->maskMobile($s->customer->mobile)] : null;
            $a['cashier'] = $s->cashier?->name;
            $a['location'] = $s->location?->name;
            if ($profit) {
                $a['cogs_amount'] = $s->cogs_amount;
            }

            return $a;
        }, ['id', 'finalized_at', 'invoice_total', 'created_at'], '-id');
    }

    public function show(Sale $sale): JsonResponse
    {
        $this->authorizePerm('sales.view', 'sales.create');

        return $this->ok($this->detail($sale));
    }

    private function detail(Sale $sale): array
    {
        $sale->load(['items', 'customer', 'cashier:id,name', 'location', 'returns.items', 'exchanges.items']);
        $data = $sale->toArray();
        $profit = $this->can('reports.profit') || $this->can('products.view_cost');
        if (! $profit) {
            unset($data['cogs_amount']);
            foreach ($data['items'] as &$i) {
                unset($i['cost_amount']);
            }
            unset($i);
            foreach ($data['returns'] as &$ret) {
                unset($ret['cost_amount']);
                foreach ($ret['items'] as &$ri) {
                    unset($ri['cost_amount']);
                }
                unset($ri);
            }
            unset($ret);
        }
        $data['payments'] = Payment::where('reference_type', 'sale')->where('reference_id', $sale->id)->orderBy('id')
            ->get(['id', 'payment_number', 'direction', 'method', 'amount', 'reference_no', 'status', 'paid_at']);
        $data['tenant'] = Tenant::find($sale->tenant_id)?->only(['name', 'legal_name', 'gstin', 'pan', 'logo_path', 'address', 'phone', 'email']);
        $data['invoice_settings'] = Tenant::find($sale->tenant_id)?->effectiveSettings()['invoice'] ?? [];

        return $data;
    }

    public function preview(CheckoutRequest $r): JsonResponse
    {
        $this->checkCreate($r);

        return $this->ok($this->sales->preview($r->validated(), $r->user()));
    }

    /** Finalise a bill – idempotent (Idempotency-Key header). */
    public function store(CheckoutRequest $r): JsonResponse
    {
        $input = $r->validated();
        if ($r->is('api/v1/sales/quick')) {
            $input['sale_type'] = 'quick';
            $r->merge(['sale_type' => 'quick']);
        }
        $this->checkCreate($r);

        return $this->idem->run($r, 'sales.store', function () use ($r, $input) {
            $sale = $this->sales->finalize($input, $r->user());

            return response()->json(['data' => $this->detail($sale), 'message' => "Invoice {$sale->invoice_number} saved."], 201);
        });
    }

    public function hold(CheckoutRequest $r): JsonResponse
    {
        $this->checkCreate($r);
        $sale = $this->sales->saveDraft($r->validated(), $r->user(), 'held');

        return $this->ok(['id' => $sale->id, 'message' => 'Bill held.'], 201);
    }

    public function quotation(CheckoutRequest $r): JsonResponse
    {
        $this->checkCreate($r);
        $sale = $this->sales->saveDraft($r->validated(), $r->user(), 'quotation');

        return $this->ok($this->detail($sale), 201);
    }

    /** Re-load a held bill / quotation into the cart (original cart input). */
    public function resume(Sale $sale): JsonResponse
    {
        $this->authorizePerm('sales.create', 'sales.quick_sale');
        if (! in_array($sale->status, ['held', 'quotation'], true)) {
            abort(422, 'Only held bills and quotations can be resumed.');
        }

        return $this->ok(['from_sale_id' => $sale->id, 'input' => $sale->calc_snapshot['input'] ?? [], 'status' => $sale->status]);
    }

    public function discardDraft(Sale $sale): JsonResponse
    {
        $this->authorizePerm('sales.create', 'sales.quick_sale');
        if (! in_array($sale->status, ['held', 'quotation', 'draft'], true)) {
            abort(422, 'Finalised invoices cannot be discarded.');
        }
        $sale->forceFill(['status' => 'converted', 'notes' => trim(($sale->notes ?? '')."\nDiscarded")])->save();
        $this->audit->log('sale.draft_discarded', $sale);

        return response()->json(['message' => 'Discarded.']);
    }

    public function cancel(Request $r, Sale $sale): JsonResponse
    {
        $this->authorizePerm('sales.view');
        $d = $r->validate(['reason' => ['required', 'string', 'min:5', 'max:500'], 'approval_id' => ['nullable', 'integer']]);
        $res = $this->sales->requestCancel($sale, $d['reason'], $r->user(), $d['approval_id'] ?? null);

        return response()->json($res['status'] === 'cancelled'
            ? ['message' => 'Invoice cancelled. Stock and payments reversed.', 'status' => 'cancelled']
            : ['message' => 'Cancellation sent for manager approval.', 'status' => 'pending', 'approval_id' => $res['approval']->id], $res['status'] === 'cancelled' ? 200 : 202);
    }

    public function collect(Request $r, Sale $sale): JsonResponse
    {
        $this->authorizePerm('payments.collect');
        $d = $r->validate([
            'payments' => ['required', 'array', 'min:1'], 'payments.*.method' => ['required', Rule::in(['cash', 'card', 'upi', 'bank', 'cheque'])],
            'payments.*.amount' => ['required', 'numeric', 'gt:0'], 'payments.*.reference_no' => ['nullable', 'string', 'max:80'],
        ]);

        return $this->idem->run($r, 'sales.collect.'.$sale->id, fn () => response()->json(['data' => $this->sales->collectDue($sale, $d['payments'], $r->user()), 'message' => 'Payment received.']));
    }

    /** Print / reprint counter with audit trail. */
    public function printed(Request $r, Sale $sale): JsonResponse
    {
        $reprint = $sale->print_count > 0;
        $this->authorizePerm($reprint ? 'sales.reprint' : 'sales.print');
        $sale->increment('print_count');
        $this->audit->log($reprint ? 'sale.reprinted' : 'sale.printed', $sale, null, ['count' => $sale->print_count, 'format' => $r->input('format', 'a4')]);

        return $this->ok(['print_count' => $sale->print_count]);
    }

    public function pdf(Request $r, Sale $sale)
    {
        $this->authorizePerm($sale->print_count > 0 ? 'sales.reprint' : 'sales.print');
        $format = in_array($r->query('format'), ['a4', 'a5', 'thermal'], true) ? $r->query('format') : 'a4';
        $data = $this->detail($sale);
        $sale->increment('print_count');
        $this->audit->log('sale.pdf', $sale, null, ['format' => $format]);
        $paper = match ($format) { 'a5' => 'a5', 'thermal' => [0, 0, 226.77, 1000], default => 'a4' };
        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('pdf.invoice', ['s' => $data, 'format' => $format, 'exchange' => ExchangeTransaction::with('items')->where('sale_id', $sale->id)->get()])->setPaper($paper);

        return $pdf->download(str_replace('/', '-', $sale->invoice_number ?? 'quotation-'.$sale->id).'.pdf');
    }

    // ---------------------------------------------------------------- returns

    public function previewReturn(Request $r, Sale $sale): JsonResponse
    {
        $this->authorizePerm('sales.return');
        $d = $r->validate(['items' => ['required', 'array', 'min:1'], 'items.*.sale_item_id' => ['required', 'integer'],
            'items.*.net_weight' => ['nullable', 'numeric', 'gt:0'], 'items.*.quantity' => ['nullable', 'numeric', 'gt:0']]);
        $c = $this->returns->calculate($sale, $d['items']);
        $c['lines'] = array_map(fn ($l) => collect($l)->except(['sale_item', 'cost_amount'])->all() + ['sale_item_id' => $l['sale_item']->id, 'item_name' => $l['sale_item']->item_name], $c['lines']);
        unset($c['cost']);

        return $this->ok($c);
    }

    public function storeReturn(Request $r, Sale $sale): JsonResponse
    {
        $this->authorizePerm('sales.return');
        $d = $r->validate([
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'settlement' => ['required', Rule::in(['refund', 'credit_note', 'adjust_due'])],
            'refund_method' => ['nullable', Rule::in(['cash', 'card', 'upi', 'bank'])],
            'reference_no' => ['nullable', 'string', 'max:80'],
            'approval_id' => ['nullable', 'integer'],
            'items' => ['required', 'array', 'min:1'], 'items.*.sale_item_id' => ['required', 'integer'],
            'items.*.net_weight' => ['nullable', 'numeric', 'gt:0'], 'items.*.quantity' => ['nullable', 'numeric', 'gt:0'],
        ]);

        return $this->idem->run($r, 'sales.return.'.$sale->id, function () use ($sale, $d, $r) {
            $res = $this->returns->requestOrCreate($sale, $d, $r->user());
            if ($res['status'] === 'pending') {
                return response()->json(['message' => 'Refund sent for manager approval.', 'status' => 'pending', 'approval_id' => $res['approval']->id], 202);
            }

            return response()->json(['message' => "Return {$res['return']->return_number} saved.", 'status' => 'completed', 'data' => $res['return']], 201);
        });
    }

    public function returnsIndex(Request $r): JsonResponse
    {
        $this->authorizePerm('sales.view');
        [$from, $to] = $this->dateRange($r);
        $q = SaleReturn::with(['sale:id,invoice_number', 'customer:id,name', 'creator:id,name'])
            ->forLocations($this->locationFilter($r) ?? [$this->ctx()->requireLocation()])->whereBetween('created_at', [$from, $to]);

        return $this->page($q, $r, fn ($x) => collect($x->toArray())->except('cost_amount')->all(), ['id', 'created_at'], '-id');
    }

    public function pendingInspection(Request $r): JsonResponse
    {
        $this->authorizePerm('inventory.view');
        $rows = SaleReturnItem::with(['saleItem:id,item_name,product_tag_id,sale_id', 'saleReturn:id,return_number,location_id,created_at'])
            ->where('inspection_status', 'pending')
            ->whereHas('saleReturn', fn ($q) => $q->atCurrentLocation())->orderBy('id')->limit(200)->get();

        return $this->ok($rows->map(fn ($i) => collect($i->toArray())->except('cost_amount')->all()));
    }

    public function inspect(Request $r, SaleReturnItem $item): JsonResponse
    {
        $this->authorizePerm('inventory.adjust');
        $d = $r->validate(['result' => ['required', Rule::in(['sellable', 'damaged'])], 'notes' => ['nullable', 'string', 'max:500']]);
        SaleReturn::atCurrentLocation()->findOrFail($item->sale_return_id);

        return $this->ok($this->returns->inspect($item, $d['result'], $d['notes'] ?? null));
    }
}
