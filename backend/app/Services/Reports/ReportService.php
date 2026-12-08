<?php

namespace App\Services\Reports;

use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Aggregate reports. Every query is constrained to the current tenant AND the caller's
 * authorised location ids (never widened by filters). Historical figures come from stored
 * transaction snapshots (sale_items.cost_amount etc.) – never from today's rates.
 */
class ReportService
{
    public const SOLD = ['finalized', 'partially_returned', 'returned'];

    /** key => [permission, label, group] */
    public const REPORTS = [
        'sales.daily' => ['reports.sales', 'Daily sales', 'Sales'],
        'sales.monthly' => ['reports.sales', 'Monthly sales', 'Sales'],
        'sales.location' => ['reports.sales', 'Location-wise sales', 'Sales'],
        'sales.metal' => ['reports.sales', 'Metal-wise sales', 'Sales'],
        'sales.purity' => ['reports.sales', 'Purity-wise sales', 'Sales'],
        'sales.category' => ['reports.sales', 'Category-wise sales', 'Sales'],
        'sales.product' => ['reports.sales', 'Product-wise sales', 'Sales'],
        'sales.customer' => ['reports.sales', 'Customer-wise sales', 'Sales'],
        'sales.cashier' => ['reports.sales', 'Cashier-wise sales', 'Sales'],
        'sales.payment_method' => ['reports.sales', 'Payment method-wise', 'Sales'],
        'sales.discounts' => ['reports.sales', 'Discount report', 'Sales'],
        'sales.returns' => ['reports.sales', 'Sales returns', 'Sales'],
        'sales.quick' => ['reports.sales', 'Quick sale report', 'Sales'],
        'purchases.summary' => ['reports.purchases', 'Purchase summary', 'Purchases'],
        'purchases.supplier' => ['reports.purchases', 'Supplier-wise purchases', 'Purchases'],
        'purchases.purity' => ['reports.purchases', 'Metal / purity-wise purchases', 'Purchases'],
        'purchases.returns' => ['reports.purchases', 'Purchase returns', 'Purchases'],
        'purchases.outstanding' => ['reports.purchases', 'Supplier outstanding', 'Purchases'],
        'inventory.current' => ['reports.inventory', 'Current stock', 'Inventory'],
        'inventory.valuation' => ['reports.inventory', 'Stock valuation (cost)', 'Inventory'],
        'inventory.movement' => ['reports.inventory', 'Stock movement summary', 'Inventory'],
        'inventory.old_metal' => ['reports.inventory', 'Old metal stock', 'Inventory'],
        'inventory.adjustments' => ['reports.inventory', 'Stock adjustments', 'Inventory'],
        'inventory.transfers' => ['reports.inventory', 'Transfer report', 'Inventory'],
        'inventory.low_stock' => ['reports.inventory', 'Low stock', 'Inventory'],
        'profit.invoice' => ['reports.profit', 'Invoice-wise gross profit', 'Profit'],
        'profit.product' => ['reports.profit', 'Product-wise gross profit', 'Profit'],
        'profit.category' => ['reports.profit', 'Category-wise gross profit', 'Profit'],
        'profit.metal' => ['reports.profit', 'Metal-wise gross profit', 'Profit'],
        'profit.location' => ['reports.profit', 'Location-wise gross profit', 'Profit'],
        'profit.daily' => ['reports.profit', 'Daily profit', 'Profit'],
        'profit.operating' => ['reports.profit', 'Operating profit summary', 'Profit'],
        'profit.expenses' => ['reports.profit', 'Expense report', 'Profit'],
        'exchange.summary' => ['reports.exchange', 'Old gold / silver purchases', 'Exchange'],
        'exchange.customer' => ['reports.exchange', 'Customer-wise exchange', 'Exchange'],
        'exchange.purity' => ['reports.exchange', 'Purity-wise exchange', 'Exchange'],
        'exchange.recovery' => ['reports.exchange', 'Melting & refining reconciliation', 'Exchange'],
        'gst.sales' => ['reports.tax', 'GST sales summary (rate-wise)', 'GST'],
        'gst.hsn' => ['reports.tax', 'HSN-wise summary', 'GST'],
        'gst.purchases' => ['reports.tax', 'GST purchase summary', 'GST'],
        'gst.credit_notes' => ['reports.tax', 'Credit note summary', 'GST'],
        'gst.invoices' => ['reports.tax', 'Taxable sales register', 'GST'],
    ];

    public function __construct(private TenantContext $ctx) {}

    public function run(string $key, array $f, array $locationIds): array
    {
        if (! isset(self::REPORTS[$key])) {
            throw new InvalidArgumentException('Unknown report');
        }
        $tz = 'Asia/Kolkata';
        $from = CarbonImmutable::parse($f['from'] ?? CarbonImmutable::now($tz)->startOfMonth()->toDateString(), $tz)->startOfDay()->utc();
        $to = CarbonImmutable::parse($f['to'] ?? CarbonImmutable::now($tz)->toDateString(), $tz)->endOfDay()->utc();
        $locs = $locationIds ?: [0];
        $tid = $this->ctx->requireTenant();
        $day = "to_char((s.finalized_at AT TIME ZONE '{$tz}'), 'YYYY-MM-DD')";

        $sales = fn () => DB::table('sales as s')->where('s.tenant_id', $tid)->whereIn('s.location_id', $locs)
            ->whereIn('s.status', self::SOLD)->whereBetween('s.finalized_at', [$from, $to])
            ->when($f['customer_id'] ?? null, fn ($q, $v) => $q->where('s.customer_id', $v))
            ->when($f['cashier_id'] ?? null, fn ($q, $v) => $q->where('s.created_by', $v));
        $items = fn () => $sales()->join('sale_items as si', 'si.sale_id', '=', 's.id')
            ->when($f['metal_id'] ?? null, fn ($q, $v) => $q->where('si.metal_id', $v))
            ->when($f['purity_id'] ?? null, fn ($q, $v) => $q->where('si.purity_id', $v))
            ->when($f['category_id'] ?? null, fn ($q, $v) => $q->where('si.category_id', $v));
        $itemAgg = 'COUNT(DISTINCT s.id) AS invoices, SUM(si.quantity) AS qty, SUM(si.net_weight) AS net_weight, SUM(si.taxable_amount) AS taxable, SUM(si.tax_amount) AS tax, SUM(si.line_total) AS total';
        $profitAgg = 'SUM(si.taxable_amount) AS revenue, SUM(COALESCE(ri.r_taxable,0)) AS returns, SUM(si.taxable_amount) - SUM(COALESCE(ri.r_taxable,0)) AS net_revenue,
            SUM(si.cost_amount) - SUM(COALESCE(ri.r_cost,0)) AS cogs,
            SUM(si.taxable_amount) - SUM(COALESCE(ri.r_taxable,0)) - (SUM(si.cost_amount) - SUM(COALESCE(ri.r_cost,0))) AS gross_profit';
        $withReturns = function (Builder $q) {
            return $q->leftJoinSub(DB::table('sale_return_items')->groupBy('sale_item_id')
                ->selectRaw('sale_item_id, SUM(taxable_amount) AS r_taxable, SUM(cost_amount) AS r_cost'), 'ri', 'ri.sale_item_id', '=', 'si.id');
        };
        $margin = fn ($rows) => collect($rows)->map(function ($r) {
            $r = (array) $r;
            if (isset($r['net_revenue'])) {
                $r['margin_pct'] = bccomp((string) $r['net_revenue'], '0', 2) === 0 ? '0.00' : bcmul(bcdiv((string) $r['gross_profit'], (string) $r['net_revenue'], 6), '100', 2);
            }

            return $r;
        })->all();

        $rows = match ($key) {
            'sales.daily' => $sales()->selectRaw("{$day} AS date, COUNT(*) AS invoices, SUM(total_net_weight) AS net_weight, SUM(discount_amount) AS discount, SUM(taxable_amount) AS taxable, SUM(tax_amount) AS tax, SUM(invoice_total) AS total, SUM(exchange_credit) AS exchange_credit, SUM(returned_amount) AS returns")->groupByRaw($day)->orderByRaw($day)->get(),
            'sales.monthly' => $sales()->selectRaw("to_char((s.finalized_at AT TIME ZONE '{$tz}'), 'YYYY-MM') AS month, COUNT(*) AS invoices, SUM(total_net_weight) AS net_weight, SUM(taxable_amount) AS taxable, SUM(tax_amount) AS tax, SUM(invoice_total) AS total")->groupByRaw('1')->orderByRaw('1')->get(),
            'sales.location' => $sales()->join('business_locations as l', 'l.id', '=', 's.location_id')->selectRaw('l.name AS location, COUNT(*) AS invoices, SUM(total_net_weight) AS net_weight, SUM(taxable_amount) AS taxable, SUM(invoice_total) AS total')->groupBy('l.name')->orderByDesc('total')->get(),
            'sales.metal' => $items()->join('metals as m', 'm.id', '=', 'si.metal_id')->selectRaw("m.name AS metal, {$itemAgg}")->groupBy('m.name')->get(),
            'sales.purity' => $items()->join('metals as m', 'm.id', '=', 'si.metal_id')->selectRaw("m.name AS metal, si.purity_label AS purity, {$itemAgg}")->groupBy('m.name', 'si.purity_label')->orderBy('m.name')->get(),
            'sales.category' => $items()->leftJoin('categories as c', 'c.id', '=', 'si.category_id')->selectRaw("COALESCE(c.name,'-') AS category, {$itemAgg}")->groupBy('c.name')->orderByDesc('total')->get(),
            'sales.product' => $items()->join('products as p', 'p.id', '=', 'si.product_id')->selectRaw("p.sku, p.name AS product, {$itemAgg}")->groupBy('p.sku', 'p.name')->orderByDesc('total')->limit(500)->get(),
            'sales.customer' => $sales()->join('customers as c', 'c.id', '=', 's.customer_id')->selectRaw("c.name AS customer, c.mobile, COUNT(*) AS invoices, SUM(total_net_weight) AS net_weight, SUM(invoice_total) AS total, SUM(balance_due) AS due")->groupBy('c.name', 'c.mobile')->orderByDesc('total')->limit(500)->get(),
            'sales.cashier' => $sales()->join('users as u', 'u.id', '=', 's.created_by')->selectRaw('u.name AS cashier, COUNT(*) AS invoices, SUM(discount_amount) AS discount, SUM(invoice_total) AS total')->groupBy('u.name')->orderByDesc('total')->get(),
            'sales.payment_method' => DB::table('payments as p')->where('p.tenant_id', $tid)->whereIn('p.location_id', $locs)->where('p.status', '<>', 'failed')->whereBetween('p.paid_at', [$from, $to])
                ->when($f['method'] ?? null, fn ($q, $v) => $q->where('p.method', $v))
                ->selectRaw("p.method, SUM(CASE WHEN direction='in' THEN amount ELSE 0 END) AS received, SUM(CASE WHEN direction='out' THEN amount ELSE 0 END) AS paid_out, SUM(CASE WHEN direction='in' THEN amount ELSE -amount END) AS net, COUNT(*) AS count")->groupBy('p.method')->get(),
            'sales.discounts' => $sales()->where('s.discount_amount', '>', 0)->join('users as u', 'u.id', '=', 's.created_by')->leftJoin('customers as c', 'c.id', '=', 's.customer_id')
                ->selectRaw("s.invoice_number, {$day} AS date, u.name AS cashier, c.name AS customer, s.gross_amount, s.discount_amount, ROUND(s.discount_amount * 100 / NULLIF(s.gross_amount,0), 2) AS discount_pct")->orderBy('s.finalized_at')->get(),
            'sales.returns' => DB::table('sale_returns as r')->join('sales as s', 's.id', '=', 'r.sale_id')->where('r.tenant_id', $tid)->whereIn('r.location_id', $locs)->whereBetween('r.created_at', [$from, $to])
                ->selectRaw("r.return_number, s.invoice_number, to_char((r.created_at AT TIME ZONE '{$tz}'), 'YYYY-MM-DD') AS date, r.settlement, r.taxable_amount, r.tax_amount, r.total_amount, r.reason")->orderBy('r.id')->get(),
            'sales.quick' => $sales()->where('s.sale_type', 'quick')->join('users as u', 'u.id', '=', 's.created_by')->selectRaw("s.invoice_number, {$day} AS date, u.name AS cashier, s.total_net_weight AS net_weight, s.invoice_total AS total")->orderBy('s.finalized_at')->get(),

            'purchases.summary' => $this->purchases($tid, $locs, $from, $to, $f)->selectRaw("p.purchase_date::text AS date, COUNT(*) AS purchases, SUM(p.taxable_amount) AS taxable, SUM(p.tax_amount) AS tax, SUM(p.total_amount) AS total, SUM(p.paid_amount) AS paid, SUM(p.balance_amount) AS balance")->groupBy('p.purchase_date')->orderBy('p.purchase_date')->get(),
            'purchases.supplier' => $this->purchases($tid, $locs, $from, $to, $f)->join('suppliers as su', 'su.id', '=', 'p.supplier_id')->selectRaw('su.name AS supplier, COUNT(*) AS purchases, SUM(p.total_amount) AS total, SUM(p.balance_amount) AS balance')->groupBy('su.name')->orderByDesc('total')->get(),
            'purchases.purity' => $this->purchases($tid, $locs, $from, $to, $f)->join('purchase_items as pi', 'pi.purchase_id', '=', 'p.id')->join('metals as m', 'm.id', '=', 'pi.metal_id')->join('purities as pu', 'pu.id', '=', 'pi.purity_id')
                ->selectRaw('m.name AS metal, pu.label AS purity, SUM(pi.quantity) AS qty, SUM(pi.net_weight) AS net_weight, SUM(pi.fine_weight) AS fine_weight, SUM(pi.taxable_amount) AS taxable, SUM(pi.line_total) AS total')->groupBy('m.name', 'pu.label')->get(),
            'purchases.returns' => DB::table('purchase_returns as r')->join('suppliers as su', 'su.id', '=', 'r.supplier_id')->where('r.tenant_id', $tid)->whereIn('r.location_id', $locs)->whereBetween('r.created_at', [$from, $to])
                ->selectRaw('r.return_number, su.name AS supplier, r.taxable_amount, r.tax_amount, r.total_amount, r.reason')->get(),
            'purchases.outstanding' => DB::table('suppliers')->where('tenant_id', $tid)->whereNull('deleted_at')->where('balance', '<>', 0)->selectRaw('name AS supplier, mobile, gstin, balance AS outstanding')->orderByDesc('balance')->get(),

            'inventory.current' => $this->stock($tid, $locs, $f)->selectRaw('m.name AS metal, pu.label AS purity, c.name AS category, SUM(b.quantity) AS qty, SUM(b.gross_weight) AS gross_weight, SUM(b.net_weight) AS net_weight, SUM(b.fine_weight) AS fine_weight')->groupBy('m.name', 'pu.label', 'c.name')->orderBy('m.name')->get(),
            'inventory.valuation' => $this->stock($tid, $locs, $f)->selectRaw('m.name AS metal, pu.label AS purity, SUM(b.net_weight) AS net_weight, SUM(b.fine_weight) AS fine_weight, SUM(b.cost_amount) AS cost_value, ROUND(SUM(b.cost_amount) / NULLIF(SUM(b.net_weight),0), 2) AS avg_cost_per_g')->groupBy('m.name', 'pu.label')->get(),
            'inventory.movement' => DB::table('inventory_movements as im')->where('im.tenant_id', $tid)->whereIn('im.location_id', $locs)->whereBetween('im.created_at', [$from, $to])->join('metals as m', 'm.id', '=', 'im.metal_id')
                ->when($f['metal_id'] ?? null, fn ($q, $v) => $q->where('im.metal_id', $v))
                ->selectRaw('m.name AS metal, im.movement_type, im.stock_bucket, COUNT(*) AS entries, SUM(im.quantity) AS qty, SUM(im.net_weight) AS net_weight, SUM(im.fine_weight) AS fine_weight')->groupBy('m.name', 'im.movement_type', 'im.stock_bucket')->orderBy('m.name')->get(),
            'inventory.old_metal' => DB::table('old_metal_batches as b')->join('metals as m', 'm.id', '=', 'b.metal_id')->where('b.tenant_id', $tid)->whereIn('b.location_id', $locs)
                ->selectRaw('m.name AS metal, b.status, COUNT(*) AS batches, SUM(b.gross_weight) AS gross_weight, SUM(b.recoverable_weight) AS net_weight, SUM(b.fine_weight) AS fine_weight, SUM(b.cost_amount) AS cost')->groupBy('m.name', 'b.status')->get(),
            'inventory.adjustments' => DB::table('stock_adjustments as a')->join('users as u', 'u.id', '=', 'a.requested_by')->leftJoin('users as ap', 'ap.id', '=', 'a.approved_by')->where('a.tenant_id', $tid)->whereIn('a.location_id', $locs)->whereBetween('a.created_at', [$from, $to])
                ->selectRaw("a.adjustment_number, a.adjustment_type, a.status, u.name AS requested_by, ap.name AS approved_by, a.reason, (SELECT SUM(net_weight) FROM stock_adjustment_items i WHERE i.stock_adjustment_id = a.id) AS net_weight")->orderBy('a.id')->get(),
            'inventory.transfers' => DB::table('stock_transfers as t')->join('business_locations as f', 'f.id', '=', 't.from_location_id')->join('business_locations as d', 'd.id', '=', 't.to_location_id')
                ->where('t.tenant_id', $tid)->where(fn ($q) => $q->whereIn('t.from_location_id', $locs)->orWhereIn('t.to_location_id', $locs))->whereBetween('t.created_at', [$from, $to])
                ->selectRaw('t.transfer_number, f.name AS from_location, d.name AS to_location, t.status, (SELECT COUNT(*) FROM stock_transfer_items i WHERE i.stock_transfer_id = t.id) AS items, (SELECT SUM(net_weight) FROM stock_transfer_items i WHERE i.stock_transfer_id = t.id) AS net_weight')->orderBy('t.id')->get(),
            'inventory.low_stock' => DB::table('products as p')->where('p.tenant_id', $tid)->whereNull('p.deleted_at')->where('p.status', 'active')
                ->leftJoin('inventory_balances as b', fn ($j) => $j->on('b.product_id', '=', 'p.id')->whereIn('b.location_id', $locs))
                ->selectRaw('p.sku, p.name AS product, COALESCE(SUM(b.quantity),0) AS qty, COALESCE(SUM(b.net_weight),0) AS net_weight, p.reorder_qty, p.reorder_weight')
                ->groupBy('p.id', 'p.sku', 'p.name', 'p.reorder_qty', 'p.reorder_weight')
                ->havingRaw('(p.reorder_weight > 0 AND COALESCE(SUM(b.net_weight),0) < p.reorder_weight) OR (p.reorder_qty > 0 AND COALESCE(SUM(b.quantity),0) < p.reorder_qty)')->get(),

            'profit.invoice' => $margin($withReturns($items())->selectRaw("s.invoice_number, {$day} AS date, {$profitAgg}")->groupBy('s.id', 's.invoice_number', 's.finalized_at')->orderBy('s.finalized_at')->get()),
            'profit.product' => $margin($withReturns($items())->join('products as p', 'p.id', '=', 'si.product_id')->selectRaw("p.sku, p.name AS product, SUM(si.net_weight) AS net_weight, {$profitAgg}")->groupBy('p.sku', 'p.name')->orderByDesc('gross_profit')->limit(500)->get()),
            'profit.category' => $margin($withReturns($items())->leftJoin('categories as c', 'c.id', '=', 'si.category_id')->selectRaw("COALESCE(c.name,'-') AS category, {$profitAgg}")->groupBy('c.name')->get()),
            'profit.metal' => $margin($withReturns($items())->join('metals as m', 'm.id', '=', 'si.metal_id')->selectRaw("m.name AS metal, SUM(si.net_weight) AS net_weight, SUM(si.making_amount) AS making_revenue, SUM(si.va_amount) AS va_revenue, SUM(si.discount_amount) AS discount, {$profitAgg}")->groupBy('m.name')->get()),
            'profit.location' => $margin($withReturns($items())->join('business_locations as l', 'l.id', '=', 's.location_id')->selectRaw("l.name AS location, {$profitAgg}")->groupBy('l.name')->get()),
            'profit.daily' => $margin($withReturns($items())->selectRaw("{$day} AS date, SUM(si.making_amount) AS making_revenue, SUM(si.va_amount) AS va_revenue, SUM(si.discount_amount) AS discount, {$profitAgg}")->groupByRaw($day)->orderByRaw($day)->get()),
            'profit.operating' => $this->operating($tid, $locs, $from, $to, $withReturns($items())),
            'profit.expenses' => DB::table('expenses as e')->join('expense_categories as c', 'c.id', '=', 'e.expense_category_id')->where('e.tenant_id', $tid)->whereIn('e.location_id', $locs)->where('e.status', 'posted')
                ->whereBetween('e.expense_date', [$from->setTimezone($tz)->toDateString(), $to->setTimezone($tz)->toDateString()])
                ->selectRaw('c.name AS category, COUNT(*) AS entries, SUM(e.amount) AS amount, SUM(e.tax_amount) AS tax')->groupBy('c.name')->orderByDesc('amount')->get(),

            'exchange.summary' => $this->exchanges($tid, $locs, $from, $to)->join('metals as m', 'm.id', '=', 'ei.metal_id')
                ->selectRaw('m.name AS metal, COUNT(DISTINCT e.id) AS transactions, SUM(ei.gross_weight) AS gross_weight, SUM(ei.recoverable_weight) AS net_weight, SUM(ei.fine_weight) AS fine_weight, SUM(ei.exchange_value) AS value, SUM(ei.testing_charge + ei.melting_charge + ei.other_deduction) AS deductions, SUM(ei.credit_amount) AS credit')->groupBy('m.name')->get(),
            'exchange.customer' => $this->exchanges($tid, $locs, $from, $to)->join('customers as c', 'c.id', '=', 'e.customer_id')
                ->selectRaw('c.name AS customer, COUNT(DISTINCT e.id) AS transactions, SUM(ei.fine_weight) AS fine_weight, SUM(ei.credit_amount) AS credit')->groupBy('c.name')->orderByDesc('credit')->get(),
            'exchange.purity' => $this->exchanges($tid, $locs, $from, $to)->join('metals as m', 'm.id', '=', 'ei.metal_id')
                ->selectRaw("m.name AS metal, ROUND(ei.tested_fineness) AS fineness, COUNT(*) AS items, SUM(ei.recoverable_weight) AS net_weight, SUM(ei.fine_weight) AS fine_weight, SUM(ei.credit_amount) AS credit")->groupBy('m.name', DB::raw('ROUND(ei.tested_fineness)'))->orderBy('m.name')->get(),
            'exchange.recovery' => DB::table('metal_conversion_transactions as t')->join('old_metal_batches as b', 'b.id', '=', 't.old_metal_batch_id')->join('metals as m', 'm.id', '=', 'b.metal_id')
                ->where('t.tenant_id', $tid)->whereIn('t.location_id', $locs)->whereBetween('t.created_at', [$from, $to])
                ->selectRaw('m.name AS metal, t.type, COUNT(*) AS batches, SUM(t.input_fine_weight) AS input_fine, SUM(t.output_fine_weight) AS output_fine, SUM(t.loss_weight) AS loss, ROUND(SUM(t.output_fine_weight) * 100 / NULLIF(SUM(t.input_fine_weight),0), 3) AS recovery_pct')->groupBy('m.name', 't.type')->get(),

            'gst.sales' => $items()->selectRaw("si.tax_rate, CASE WHEN s.intra_state THEN 'Intra-state' ELSE 'Inter-state' END AS supply, SUM(si.taxable_amount) AS taxable, SUM(si.cgst_amount) AS cgst, SUM(si.sgst_amount) AS sgst, SUM(si.igst_amount) AS igst, SUM(si.tax_amount) AS total_tax")->groupBy('si.tax_rate', 's.intra_state')->get(),
            'gst.hsn' => $items()->selectRaw("si.hsn_code AS hsn, 'GMS' AS uqc, SUM(si.net_weight) AS quantity, SUM(si.line_total) AS total_value, SUM(si.taxable_amount) AS taxable, SUM(si.igst_amount) AS igst, SUM(si.cgst_amount) AS cgst, SUM(si.sgst_amount) AS sgst, si.tax_rate")->groupBy('si.hsn_code', 'si.tax_rate')->get(),
            'gst.purchases' => $this->purchases($tid, $locs, $from, $to, $f)->join('suppliers as su', 'su.id', '=', 'p.supplier_id')
                ->selectRaw('p.purchase_number, p.supplier_invoice_no, p.supplier_invoice_date::text AS invoice_date, su.name AS supplier, su.gstin, p.taxable_amount, p.cgst_amount, p.sgst_amount, p.igst_amount, p.total_amount')->orderBy('p.purchase_date')->get(),
            'gst.credit_notes' => DB::table('sale_returns as r')->join('sales as s', 's.id', '=', 'r.sale_id')->leftJoin('customers as c', 'c.id', '=', 'r.customer_id')->where('r.tenant_id', $tid)->whereIn('r.location_id', $locs)->whereBetween('r.created_at', [$from, $to])
                ->selectRaw("r.return_number AS credit_note, s.invoice_number AS original_invoice, c.name AS customer, c.gstin, r.taxable_amount, r.cgst_amount, r.sgst_amount, r.igst_amount, r.total_amount")->orderBy('r.id')->get(),
            'gst.invoices' => $sales()->leftJoin('customers as c', 'c.id', '=', 's.customer_id')
                ->selectRaw("s.invoice_number, {$day} AS date, c.name AS customer, c.gstin, s.place_of_supply, s.taxable_amount, s.cgst_amount, s.sgst_amount, s.igst_amount, s.invoice_total, s.status")->orderBy('s.finalized_at')->get(),
        };

        $rows = array_map(fn ($r) => (array) $r, is_array($rows) ? $rows : $rows->all());

        return ['key' => $key, 'title' => self::REPORTS[$key][1], 'from' => $from->setTimezone($tz)->toDateString(), 'to' => $to->setTimezone($tz)->toDateString(),
            'columns' => $rows ? array_keys($rows[0]) : [], 'rows' => $rows, 'totals' => $this->totals($rows)];
    }

    private function purchases(int $tid, array $locs, $from, $to, array $f): Builder
    {
        return DB::table('purchases as p')->where('p.tenant_id', $tid)->whereIn('p.location_id', $locs)->where('p.status', 'finalized')
            ->whereBetween('p.purchase_date', [$from->setTimezone('Asia/Kolkata')->toDateString(), $to->setTimezone('Asia/Kolkata')->toDateString()])
            ->when($f['supplier_id'] ?? null, fn ($q, $v) => $q->where('p.supplier_id', $v));
    }

    private function stock(int $tid, array $locs, array $f): Builder
    {
        return DB::table('inventory_balances as b')->where('b.tenant_id', $tid)->whereIn('b.location_id', $locs)->where('b.quantity', '>', 0)
            ->join('metals as m', 'm.id', '=', 'b.metal_id')->join('purities as pu', 'pu.id', '=', 'b.purity_id')->join('categories as c', 'c.id', '=', 'b.category_id')
            ->when($f['metal_id'] ?? null, fn ($q, $v) => $q->where('b.metal_id', $v))
            ->when($f['purity_id'] ?? null, fn ($q, $v) => $q->where('b.purity_id', $v))
            ->when($f['category_id'] ?? null, fn ($q, $v) => $q->where('b.category_id', $v));
    }

    private function exchanges(int $tid, array $locs, $from, $to): Builder
    {
        return DB::table('exchange_transactions as e')->join('exchange_items as ei', 'ei.exchange_transaction_id', '=', 'e.id')
            ->where('e.tenant_id', $tid)->whereIn('e.location_id', $locs)->whereIn('e.status', ['approved', 'settled'])->whereBetween('e.created_at', [$from, $to]);
    }

    private function operating(int $tid, array $locs, $from, $to, Builder $items): array
    {
        $g = (array) $items->selectRaw('SUM(si.taxable_amount) AS revenue, SUM(COALESCE(ri.r_taxable,0)) AS returns, SUM(si.cost_amount) - SUM(COALESCE(ri.r_cost,0)) AS cogs, SUM(si.discount_amount) AS discounts, SUM(si.making_amount) AS making, SUM(si.va_amount) AS va')->first();
        $exp = (string) DB::table('expenses')->where('tenant_id', $tid)->whereIn('location_id', $locs)->where('status', 'posted')
            ->whereBetween('expense_date', [$from->setTimezone('Asia/Kolkata')->toDateString(), $to->setTimezone('Asia/Kolkata')->toDateString()])->sum('amount');
        $net = bcsub((string) ($g['revenue'] ?? 0), (string) ($g['returns'] ?? 0), 2);
        $gp = bcsub($net, (string) ($g['cogs'] ?? 0), 2);

        return [
            ['line' => 'Sales revenue (excl. GST, after discounts)', 'amount' => bcadd((string) ($g['revenue'] ?? 0), '0', 2)],
            ['line' => 'Less: sales returns', 'amount' => bcadd((string) ($g['returns'] ?? 0), '0', 2)],
            ['line' => 'Net sales revenue', 'amount' => $net],
            ['line' => 'Cost of goods sold (actual cost)', 'amount' => bcadd((string) ($g['cogs'] ?? 0), '0', 2)],
            ['line' => 'Gross profit', 'amount' => $gp],
            ['line' => 'Gross margin %', 'amount' => bccomp($net, '0', 2) === 0 ? '0.00' : bcmul(bcdiv($gp, $net, 6), '100', 2)],
            ['line' => 'Operating expenses', 'amount' => bcadd($exp, '0', 2)],
            ['line' => 'Operating profit', 'amount' => bcsub($gp, $exp, 2)],
            ['line' => 'Making charge revenue (info)', 'amount' => bcadd((string) ($g['making'] ?? 0), '0', 2)],
            ['line' => 'VA revenue (info)', 'amount' => bcadd((string) ($g['va'] ?? 0), '0', 2)],
            ['line' => 'Discounts given (info)', 'amount' => bcadd((string) ($g['discounts'] ?? 0), '0', 2)],
        ];
    }

    private function totals(array $rows): array
    {
        if (! $rows) {
            return [];
        }
        $skip = ['date', 'month', 'margin_pct', 'discount_pct', 'tax_rate', 'fineness', 'recovery_pct', 'avg_cost_per_g', 'reorder_qty', 'reorder_weight', 'mobile', 'gstin', 'sku', 'hsn', 'uqc', 'place_of_supply'];
        $t = [];
        foreach (array_keys($rows[0]) as $k) {
            if (in_array($k, $skip, true)) {
                continue;
            }
            $nums = array_filter(array_column($rows, $k), fn ($v) => is_numeric($v));
            if (count($nums) === count($rows)) {
                $t[$k] = array_reduce($nums, fn ($c, $v) => bcadd($c, (string) $v, 3), '0');
            }
        }

        return $t;
    }
}
