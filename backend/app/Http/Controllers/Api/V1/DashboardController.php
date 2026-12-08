<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Services\Rates\RateService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class DashboardController extends ApiController
{
    public function index(Request $r): JsonResponse
    {
        $this->authorizePerm('dashboard.view');
        $tid = $this->ctx()->tenantId();
        $allowed = $this->ctx()->allowedLocationIds();
        $req = $this->locationFilter($r);
        $locs = $req ? array_values(array_intersect($req, $allowed)) : [$this->ctx()->requireLocation()];
        $locs = $locs ?: [0];
        $tz = 'Asia/Kolkata';
        $start = CarbonImmutable::now($tz)->startOfDay()->utc();
        $end = CarbonImmutable::now($tz)->endOfDay()->utc();
        $canProfit = $this->can('reports.profit');
        $canPurch = $this->can('purchases.view') || $this->can('reports.purchases');
        $canFinance = $this->can('payments.view') || $this->can('reports.sales');

        $key = $this->ctx()->cacheKey('dash:'.md5(implode(',', $locs)).':'.($canProfit ? 1 : 0).($canPurch ? 1 : 0).($canFinance ? 1 : 0), false);

        $data = Cache::remember($key, 30, function () use ($tid, $locs, $start, $end, $tz, $canProfit, $canPurch, $canFinance) {
            $sold = ['finalized', 'partially_returned', 'returned'];
            $today = DB::table('sales')->where('tenant_id', $tid)->whereIn('location_id', $locs)->whereIn('status', $sold)->whereBetween('finalized_at', [$start, $end])
                ->selectRaw('COUNT(*) AS invoices, COALESCE(SUM(invoice_total),0) AS total, COALESCE(SUM(taxable_amount),0) AS taxable, COALESCE(SUM(cogs_amount),0) AS cogs, COALESCE(SUM(total_net_weight),0) AS net_weight, COALESCE(SUM(exchange_credit),0) AS exchange')->first();
            $stock = DB::table('inventory_balances as b')->join('metals as m', 'm.id', '=', 'b.metal_id')->where('b.tenant_id', $tid)->whereIn('b.location_id', $locs)
                ->groupBy('m.code', 'm.name')->get(['m.code', 'm.name', DB::raw('SUM(b.net_weight) AS net_weight'), DB::raw('SUM(b.fine_weight) AS fine_weight'), DB::raw('SUM(b.quantity) AS qty')]);
            $old = DB::table('old_metal_batches as b')->join('metals as m', 'm.id', '=', 'b.metal_id')->where('b.tenant_id', $tid)->whereIn('b.location_id', $locs)
                ->whereNotIn('b.status', ['sold', 'returned', 'converted'])->groupBy('m.code', 'm.name')
                ->get(['m.code', 'm.name', DB::raw('SUM(b.recoverable_weight) AS net_weight'), DB::raw('SUM(b.fine_weight) AS fine_weight')]);
            $trendStart = CarbonImmutable::now($tz)->subDays(13)->startOfDay()->utc();
            $trend = DB::table('sales')->where('tenant_id', $tid)->whereIn('location_id', $locs)->whereIn('status', $sold)->where('finalized_at', '>=', $trendStart)
                ->selectRaw("to_char((finalized_at AT TIME ZONE '{$tz}'), 'YYYY-MM-DD') AS date, SUM(invoice_total) AS total, COUNT(*) AS invoices")
                ->groupByRaw('1')->orderByRaw('1')->get()->keyBy('date');
            $series = [];
            for ($i = 13; $i >= 0; $i--) {
                $d = CarbonImmutable::now($tz)->subDays($i)->toDateString();
                $series[] = ['date' => $d, 'total' => $trend[$d]->total ?? '0', 'invoices' => (int) ($trend[$d]->invoices ?? 0)];
            }
            $top = DB::table('sale_items as si')->join('sales as s', 's.id', '=', 'si.sale_id')->join('products as p', 'p.id', '=', 'si.product_id')
                ->where('s.tenant_id', $tid)->whereIn('s.location_id', $locs)->whereIn('s.status', $sold)->where('s.finalized_at', '>=', CarbonImmutable::now()->subDays(30))
                ->groupBy('p.id', 'p.name')->orderByDesc(DB::raw('SUM(si.line_total)'))->limit(5)
                ->get(['p.name', DB::raw('SUM(si.net_weight) AS net_weight'), DB::raw('SUM(si.line_total) AS total'), DB::raw('COUNT(*) AS lines')]);
            $byLocation = DB::table('sales as s')->join('business_locations as l', 'l.id', '=', 's.location_id')->where('s.tenant_id', $tid)
                ->whereIn('s.location_id', $locs)->whereIn('s.status', $sold)->whereBetween('s.finalized_at', [$start, $end])
                ->groupBy('l.name')->get(['l.name', DB::raw('SUM(s.invoice_total) AS total'), DB::raw('COUNT(*) AS invoices')]);
            $recent = DB::table('sales as s')->leftJoin('customers as c', 'c.id', '=', 's.customer_id')->where('s.tenant_id', $tid)->whereIn('s.location_id', $locs)
                ->whereNotNull('s.invoice_number')->orderByDesc('s.finalized_at')->limit(8)
                ->get(['s.id', 's.invoice_number', 's.sale_type', 's.status', 's.invoice_total', 's.finalized_at', 'c.name as customer']);
            $lowStock = DB::table('products as p')->where('p.tenant_id', $tid)->whereNull('p.deleted_at')->where('p.status', 'active')
                ->leftJoin('inventory_balances as b', fn ($j) => $j->on('b.product_id', '=', 'p.id')->whereIn('b.location_id', $locs))
                ->groupBy('p.id', 'p.reorder_weight', 'p.reorder_qty')
                ->havingRaw('(p.reorder_weight > 0 AND COALESCE(SUM(b.net_weight),0) < p.reorder_weight) OR (p.reorder_qty > 0 AND COALESCE(SUM(b.quantity),0) < p.reorder_qty)')
                ->select('p.id')->get()->count();

            $out = [
                'today' => ['invoices' => (int) $today->invoices, 'sales' => $today->total, 'net_weight_sold' => $today->net_weight, 'exchange_credit' => $today->exchange],
                'stock' => $stock, 'old_metal' => $old, 'trend' => $series, 'top_products' => $top, 'by_location' => $byLocation,
                'recent' => $recent, 'low_stock_count' => $lowStock,
                'pending_approvals' => DB::table('approval_requests')->where('tenant_id', $tid)->where('status', 'pending')->where(fn ($q) => $q->whereNull('location_id')->orWhereIn('location_id', $locs))->count(),
            ];
            if ($canProfit) {
                $out['today']['gross_profit'] = bcsub((string) $today->taxable, (string) $today->cogs, 2);
                $out['today']['expenses'] = (string) DB::table('expenses')->where('tenant_id', $tid)->whereIn('location_id', $locs)->where('status', 'posted')->where('expense_date', CarbonImmutable::now($tz)->toDateString())->sum('amount');
            }
            if ($canPurch) {
                $out['today']['purchases'] = (string) DB::table('purchases')->where('tenant_id', $tid)->whereIn('location_id', $locs)->where('status', 'finalized')->where('purchase_date', CarbonImmutable::now($tz)->toDateString())->sum('total_amount');
                $out['supplier_outstanding'] = (string) DB::table('suppliers')->where('tenant_id', $tid)->whereNull('deleted_at')->where('balance', '>', 0)->sum('balance');
            }
            if ($canFinance) {
                $out['payments_today'] = DB::table('payments')->where('tenant_id', $tid)->whereIn('location_id', $locs)->where('status', 'completed')->whereBetween('paid_at', [$start, $end])
                    ->groupBy('method')->get(['method', DB::raw("SUM(CASE WHEN direction='in' THEN amount ELSE -amount END) AS net")]);
                $out['customer_outstanding'] = (string) DB::table('customers')->where('tenant_id', $tid)->whereNull('deleted_at')->where('balance', '>', 0)->sum('balance');
            }

            return $out;
        });
        $data['rates'] = collect(app(RateService::class)->current())->filter(fn ($r) => $r['is_reference'] || in_array($r['label'], ['22K', '18K', '925'], true))->values();

        return $this->ok($data);
    }
}
