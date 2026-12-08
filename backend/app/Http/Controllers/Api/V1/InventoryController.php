<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Models\InventoryBalance;
use App\Models\InventoryMovement;
use App\Models\StockAdjustment;
use App\Models\StockCount;
use App\Models\StockTransfer;
use App\Services\Inventory\AdjustmentService;
use App\Services\Inventory\TransferService;
use App\Services\Support\IdempotencyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class InventoryController extends ApiController
{
    public function __construct(private TransferService $transfers, private AdjustmentService $adjustments, private IdempotencyService $idem) {}

    /** Stock summary grouped by metal / purity / category for authorised locations. */
    public function summary(Request $r): JsonResponse
    {
        $this->authorizePerm('inventory.view');
        $locs = $this->locationFilter($r) ?? [$this->ctx()->requireLocation()];
        $cost = $this->can('products.view_cost');
        $group = in_array($r->query('group'), ['metal', 'purity', 'category', 'location', 'product'], true) ? $r->query('group') : 'purity';
        $q = InventoryBalance::forLocations($locs)->where('inventory_balances.quantity', '>', 0)
            ->join('metals as m', 'm.id', '=', 'inventory_balances.metal_id')
            ->join('purities as p', 'p.id', '=', 'inventory_balances.purity_id')
            ->join('categories as c', 'c.id', '=', 'inventory_balances.category_id')
            ->join('business_locations as l', 'l.id', '=', 'inventory_balances.location_id')
            ->join('products as pr', 'pr.id', '=', 'inventory_balances.product_id');
        $cols = match ($group) {
            'metal' => ['m.name as metal'],
            'purity' => ['m.name as metal', 'p.label as purity'],
            'category' => ['m.name as metal', 'c.name as category'],
            'location' => ['l.name as location', 'm.name as metal'],
            'product' => ['pr.id as product_id', 'pr.name as product', 'pr.sku', 'm.name as metal', 'p.label as purity', 'l.name as location'],
        };
        $groupBy = array_map(fn ($c) => explode(' as ', $c)[0], $cols);
        $aggs = [DB::raw('SUM(inventory_balances.quantity) AS quantity'), DB::raw('SUM(inventory_balances.gross_weight) AS gross_weight'),
            DB::raw('SUM(inventory_balances.net_weight) AS net_weight'), DB::raw('SUM(inventory_balances.fine_weight) AS fine_weight')];
        if ($cost) {
            $aggs[] = DB::raw('SUM(inventory_balances.cost_amount) AS cost_amount');
        }
        $rows = $q->select(array_merge($cols, $aggs))->groupBy($groupBy)->orderBy($groupBy[0])->get();

        // Old metal (kept separate from saleable stock).
        $old = DB::table('old_metal_batches as b')->join('metals as m', 'm.id', '=', 'b.metal_id')
            ->whereIn('b.location_id', array_values(array_intersect($locs, $this->ctx()->allowedLocationIds())) ?: [0])
            ->whereNotIn('b.status', ['sold', 'returned', 'converted'])
            ->groupBy('m.name')->get(['m.name as metal', DB::raw('COUNT(*) AS batches'), DB::raw('SUM(b.recoverable_weight) AS net_weight'), DB::raw('SUM(b.fine_weight) AS fine_weight')]);
        $transit = DB::table('product_tags')->where('status', 'in_transit')->count();

        return $this->ok(['group' => $group, 'rows' => $rows, 'old_metal' => $old, 'in_transit_tags' => $transit]);
    }

    public function movements(Request $r): JsonResponse
    {
        $this->authorizePerm('inventory.view');
        [$from, $to] = $this->dateRange($r);
        $cost = $this->can('products.view_cost');
        $q = InventoryMovement::with(['product:id,name,sku', 'tag:id,tag_number', 'creator:id,name'])
            ->forLocations($this->locationFilter($r) ?? [$this->ctx()->requireLocation()])
            ->whereBetween('created_at', [$from, $to])
            ->when($r->query('product_id'), fn ($q, $v) => $q->where('product_id', $v))
            ->when($r->query('movement_type'), fn ($q, $v) => $q->where('movement_type', $v))
            ->when($r->query('bucket'), fn ($q, $v) => $q->where('stock_bucket', $v))
            ->when($r->query('metal_id'), fn ($q, $v) => $q->where('metal_id', $v));

        return $this->page($q, $r, fn ($m) => $cost ? $m->toArray() : collect($m->toArray())->except('cost_amount')->all(), ['id', 'created_at'], '-id');
    }

    /** Stock aging for tagged items (days since received). */
    public function aging(Request $r): JsonResponse
    {
        $this->authorizePerm('reports.inventory', 'inventory.view');
        $loc = $this->locationFilter($r) ?? [$this->ctx()->requireLocation()];
        $rows = DB::table('product_tags as t')->join('products as p', 'p.id', '=', 't.product_id')->join('metals as m', 'm.id', '=', 'p.metal_id')
            ->whereIn('t.location_id', array_values(array_intersect($loc, $this->ctx()->allowedLocationIds())) ?: [0])->where('t.status', 'in_stock')
            ->selectRaw("m.name AS metal,
                CASE WHEN now() - t.received_at < interval '30 days' THEN '0-30'
                     WHEN now() - t.received_at < interval '90 days' THEN '31-90'
                     WHEN now() - t.received_at < interval '180 days' THEN '91-180'
                     WHEN now() - t.received_at < interval '365 days' THEN '181-365' ELSE '365+' END AS bucket,
                COUNT(*) AS items, SUM(t.net_weight) AS net_weight")
            ->groupBy('metal', 'bucket')->orderBy('metal')->get();

        return $this->ok($rows);
    }

    // ================================================================ transfers

    public function transfers(Request $r): JsonResponse
    {
        $this->authorizePerm('inventory.view', 'inventory.transfer');
        $allowed = $this->ctx()->allowedLocationIds() ?: [0];
        $q = StockTransfer::with(['fromLocation:id,name', 'toLocation:id,name', 'creator:id,name'])->withCount('items')
            ->where(fn ($q) => $q->whereIn('from_location_id', $allowed)->orWhereIn('to_location_id', $allowed))
            ->when($r->query('direction') === 'incoming', fn ($q) => $q->where('to_location_id', $this->ctx()->requireLocation()))
            ->when($r->query('direction') === 'outgoing', fn ($q) => $q->where('from_location_id', $this->ctx()->requireLocation()))
            ->when($r->query('status'), fn ($q, $v) => $q->where('status', $v));

        return $this->page($q, $r, null, ['id', 'created_at'], '-id');
    }

    private function findTransfer(int $id): StockTransfer
    {
        $allowed = $this->ctx()->allowedLocationIds() ?: [0];

        return StockTransfer::where(fn ($q) => $q->whereIn('from_location_id', $allowed)->orWhereIn('to_location_id', $allowed))->findOrFail($id);
    }

    public function showTransfer(int $id): JsonResponse
    {
        $this->authorizePerm('inventory.view', 'inventory.transfer');
        $t = $this->findTransfer($id)->load(['items.product:id,name,sku', 'items.tag:id,tag_number', 'fromLocation:id,name', 'toLocation:id,name',
            'creator:id,name', 'approver:id,name', 'dispatcher:id,name', 'receiver:id,name']);
        $a = $t->toArray();
        if (! $this->can('products.view_cost')) {
            foreach ($a['items'] as &$i) {
                unset($i['cost_amount']);
            }
            unset($i);
        }

        return $this->ok($a);
    }

    public function storeTransfer(Request $r): JsonResponse
    {
        $this->authorizePerm('inventory.transfer');
        $d = $r->validate([
            'to_location_id' => ['required', 'integer'], 'notes' => ['nullable', 'string', 'max:500'], 'submit' => ['boolean'], 'reason' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1', 'max:500'], 'items.*.product_tag_id' => ['nullable', 'integer'], 'items.*.product_id' => ['nullable', 'integer'],
            'items.*.quantity' => ['nullable', 'numeric', 'gt:0'], 'items.*.gross_weight' => ['nullable', 'numeric', 'gt:0'], 'items.*.net_weight' => ['required_without:items.*.product_tag_id', 'nullable', 'numeric', 'gt:0'],
        ]);

        return $this->idem->run($r, 'transfers.store', fn () => response()->json(['data' => $this->transfers->create($d, $r->user()), 'message' => 'Transfer saved.'], 201));
    }

    public function transferAction(Request $r, int $id, string $action): JsonResponse
    {
        $t = $this->findTransfer($id);
        $u = $r->user();
        $res = match ($action) {
            'submit' => $this->transfers->submit($t, $u, $r->input('reason')),
            'dispatch' => $this->transfers->dispatch($t, $u),
            'receive' => $this->transfers->receive($t, $u),
            'cancel' => $this->transfers->cancel($t, $u, (string) $r->validate(['reason' => ['required', 'string', 'max:500']])['reason']),
            default => abort(404),
        };
        $msg = ['submit' => 'Sent for approval.', 'dispatch' => 'Dispatched – stock is in transit.', 'receive' => 'Received – stock added.', 'cancel' => 'Transfer cancelled.'][$action];

        return response()->json(['data' => $res, 'message' => $msg]);
    }

    // ================================================================ adjustments

    public function adjustments(Request $r): JsonResponse
    {
        $this->authorizePerm('inventory.view', 'inventory.adjust');
        $q = StockAdjustment::with(['requester:id,name', 'approver:id,name'])->withCount('items')
            ->forLocations($this->locationFilter($r) ?? [$this->ctx()->requireLocation()])
            ->when($r->query('status'), fn ($q, $v) => $q->where('status', $v));

        return $this->page($q, $r, fn ($a) => $this->can('products.view_cost') ? $a : collect($a->toArray())->all(), ['id', 'created_at'], '-id');
    }

    public function showAdjustment(StockAdjustment $adjustment): JsonResponse
    {
        $this->authorizePerm('inventory.view', 'inventory.adjust');

        return $this->ok($adjustment->load(['items.product:id,name,sku', 'items.tag:id,tag_number', 'requester:id,name', 'approver:id,name']));
    }

    public function storeAdjustment(Request $r): JsonResponse
    {
        $this->authorizePerm('inventory.adjust');
        $d = $r->validate([
            'adjustment_type' => ['required', Rule::in(['gain', 'loss', 'damage', 'opening'])], 'reason' => ['required', 'string', 'min:5', 'max:500'],
            'auto_approve' => ['boolean'], 'stock_count_id' => ['nullable', 'integer'],
            'items' => ['required', 'array', 'min:1', 'max:300'], 'items.*.product_id' => ['nullable', 'integer'], 'items.*.product_tag_id' => ['nullable', 'integer'],
            'items.*.tag_number' => ['nullable', 'string', 'max:40'], 'items.*.huid' => ['nullable', 'string', 'size:6'],
            'items.*.quantity' => ['nullable', 'numeric', 'gt:0'], 'items.*.gross_weight' => ['nullable', 'numeric', 'gt:0'],
            'items.*.stone_weight' => ['nullable', 'numeric', 'min:0'], 'items.*.other_weight' => ['nullable', 'numeric', 'min:0'],
            'items.*.net_weight' => ['nullable', 'numeric', 'gt:0'], 'items.*.cost_amount' => ['nullable', 'numeric', 'min:0'],
        ]);
        if (in_array($d['adjustment_type'], ['gain', 'opening'], true)) {
            foreach ($d['items'] as $i => $it) {
                if (empty($it['gross_weight'])) {
                    abort(422, "Item ".($i + 1).": gross weight is required.");
                }
            }
        }

        return $this->idem->run($r, 'adjustments.store', function () use ($d, $r) {
            $a = $this->adjustments->create($d, $r->user());

            return response()->json(['data' => $a, 'message' => $a->status === 'approved' ? 'Adjustment applied.' : 'Adjustment sent for approval.'], 201);
        });
    }

    // ================================================================ stock counts

    public function counts(Request $r): JsonResponse
    {
        $this->authorizePerm('inventory.stock_count', 'inventory.view');

        return $this->page(StockCount::with('creator:id,name')->withCount('items')->atCurrentLocation(), $r, null, ['id'], '-id');
    }

    public function showCount(StockCount $count): JsonResponse
    {
        $this->authorizePerm('inventory.stock_count', 'inventory.view');

        return $this->ok($count->load('items.product:id,name,sku,stock_type'));
    }

    public function openCount(Request $r): JsonResponse
    {
        $this->authorizePerm('inventory.stock_count');

        return $this->ok($this->adjustments->openCount($r->input('notes'), $r->user()), 201);
    }

    public function recordCount(Request $r, StockCount $count): JsonResponse
    {
        $this->authorizePerm('inventory.stock_count');
        $d = $r->validate(['rows' => ['required', 'array'], 'rows.*.product_id' => ['required', 'integer'], 'rows.*.counted_quantity' => ['nullable', 'numeric', 'min:0'],
            'rows.*.counted_net_weight' => ['nullable', 'numeric', 'min:0'], 'rows.*.scanned_tags' => ['nullable', 'array']]);

        return $this->ok($this->adjustments->recordCount($count, $d['rows']));
    }

    public function submitCount(Request $r, StockCount $count): JsonResponse
    {
        $this->authorizePerm('inventory.stock_count');

        return $this->ok($this->adjustments->submitCount($count, $r->user()));
    }
}
