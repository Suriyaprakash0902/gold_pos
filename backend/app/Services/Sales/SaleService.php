<?php

namespace App\Services\Sales;

use App\Models\BusinessLocation;
use App\Models\Customer;
use App\Models\ExchangeTransaction;
use App\Models\Product;
use App\Models\ProductTag;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockPool;
use App\Models\TaxRate;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Access\AccessService;
use App\Services\Approvals\ApprovalService;
use App\Services\Audit\AuditService;
use App\Services\Chit\ChitService;
use App\Services\Exchange\ExchangeService;
use App\Services\Finance\JournalService;
use App\Services\Finance\LedgerService;
use App\Services\Finance\PaymentService;
use App\Services\Inventory\InventoryService;
use App\Services\Pricing\PricingEngine;
use App\Services\Rates\RateService;
use App\Services\Support\NumberService;
use App\Support\Decimal\Dec;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SaleService
{
    public function __construct(
        private TenantContext $ctx,
        private PricingEngine $engine,
        private RateService $rates,
        private InventoryService $inventory,
        private AccessService $access,
        private ApprovalService $approvals,
        private PaymentService $payments,
        private LedgerService $ledger,
        private JournalService $journal,
        private NumberService $numbers,
        private AuditService $audit,
        private ExchangeService $exchange,
        private ChitService $chits,
    ) {}

    /**
     * Totals with chit redemption: chits settle what is left after old-metal credit,
     * any chit value above that goes to the customer's advance.
     */
    private function totalsWithChits(array $lines, array $settings, string $exchangeCredit, string $advance, array $chits): array
    {
        $base = ['rounding_step' => $settings['rounding_step'] ?? '1', 'exchange_credit' => $exchangeCredit];
        $chitApplied = '0';
        if ($chits) {
            $gross = $this->engine->invoice(array_column($lines, 'calc'), $base);
            $chits = ChitService::allocate($chits, Dec::sub($gross['invoice_total'], $exchangeCredit));
            $chitApplied = array_reduce($chits, fn ($s, $c) => Dec::add($s, $c['applied']), '0');
        }
        $totals = $this->engine->invoice(array_column($lines, 'calc'), $base + ['advance_applied' => $advance, 'chit_applied' => $chitApplied]);
        $totals['chit_value'] = Dec::money(array_reduce($chits, fn ($s, $c) => Dec::add($s, $c['valuation']['value']), '0'));
        $totals['chit_to_advance'] = Dec::money(array_reduce($chits, fn ($s, $c) => Dec::add($s, $c['to_advance']), '0'));

        return [$totals, $chits];
    }

    private function chitSummary(array $chits): array
    {
        return array_map(fn ($c) => [
            'id' => $c['enrollment']->id, 'enrollment_number' => $c['enrollment']->enrollment_number,
            'value' => $c['valuation']['value'], 'bonus' => $c['valuation']['bonus'], 'applied' => $c['applied'], 'to_advance' => $c['to_advance'],
        ], $chits);
    }

    // =================================================================== resolution

    private function location(): BusinessLocation
    {
        return BusinessLocation::findOrFail($this->ctx->requireLocation());
    }

    private function settings(): array
    {
        return Tenant::findOrFail($this->ctx->requireTenant())->effectiveSettings();
    }

    public function isIntraState(?Customer $customer, BusinessLocation $loc): bool
    {
        $locState = $loc->state_code ?: ($loc->gstin ? substr($loc->gstin, 0, 2) : null);
        $custState = $customer?->state_code ?: ($customer?->gstin ? substr($customer->gstin, 0, 2) : null);

        return ! $locState || ! $custState || $locState === $custState;
    }

    private function defaultTaxRate(): string
    {
        static $memo = [];
        $tid = $this->ctx->requireTenant();

        return $memo[$tid] ??= (string) (TaxRate::where('is_default', true)->where('is_active', true)->value('rate') ?? '3');
    }

    /**
     * Turn cart input into engine inputs + stock references.
     * $lock = true inside finalisation: tags are locked FOR UPDATE.
     */
    public function resolveLines(array $items, bool $intra, bool $lock, bool $allowNew = false): array
    {
        $locId = $this->ctx->requireLocation();
        $seenTags = [];
        $out = [];
        $taxInclusive = (bool) ($this->settings()['tax_inclusive'] ?? false);

        foreach (array_values($items) as $i => $it) {
            $tag = null;
            $isNew = ! empty($it['new_product']);
            if ($isNew) {
                // Quick Sale item that is not in stock: product is found/created at finalisation,
                // and the weight is brought into stock (opening) and sold in the same bill.
                if (! $allowNew) {
                    throw ValidationException::withMessages(["items.{$i}.new_product" => 'Items without stock can only be sold through Quick Sale.']);
                }
                $product = $this->newItemProduct($it, $i, $lock);
            } elseif (! empty($it['product_tag_id'])) {
                $tagId = (int) $it['product_tag_id'];
                if (isset($seenTags[$tagId])) {
                    throw ValidationException::withMessages(["items.{$i}.product_tag_id" => 'The same tagged item is in the bill twice.']);
                }
                $seenTags[$tagId] = true;
                $tag = $lock
                    ? $this->inventory->lockAvailableTag($tagId, $locId)
                    : ProductTag::where('location_id', $locId)->find($tagId);
                if (! $tag) {
                    throw ValidationException::withMessages(["items.{$i}.product_tag_id" => 'Tagged item not found at this location.']);
                }
                if (! $lock && $tag->status !== 'in_stock') {
                    throw ValidationException::withMessages(["items.{$i}.product_tag_id" => "Tag {$tag->tag_number} is {$tag->status}."]);
                }
                $product = Product::with(['purity', 'taxRate'])->findOrFail($tag->product_id);
            } else {
                if (empty($it['product_id'])) {
                    throw ValidationException::withMessages(["items.{$i}.product_id" => 'Select a product or scan a tag.']);
                }
                $product = Product::with(['purity', 'taxRate'])->findOrFail($it['product_id']);
                if ($product->stock_type === 'tagged') {
                    throw ValidationException::withMessages(["items.{$i}.product_tag_id" => "{$product->name} is a tagged product – scan or select the tag."]);
                }
            }
            if ($product->status !== 'active') {
                throw ValidationException::withMessages(["items.{$i}.product_id" => "{$product->name} is inactive."]);
            }

            $rate = $this->rates->requireForBilling($product->purity, 'sell', $locId);
            $systemRate = $rate['rate_per_gram'];
            $appliedRate = isset($it['rate']) && $it['rate'] !== '' && $it['rate'] !== null ? Dec::rate($it['rate']) : $systemRate;

            $src = $tag ?? $product;
            $in = [
                'rate' => $appliedRate,
                'gross_weight' => $tag ? $tag->gross_weight : ($it['gross_weight'] ?? '0'),
                'stone_weight' => $tag ? $tag->stone_weight : ($it['stone_weight'] ?? '0'),
                'other_weight' => $tag ? $tag->other_weight : ($it['other_weight'] ?? '0'),
                'fineness' => $product->purity->fineness,
                'quantity' => $tag ? '1' : (string) ($it['quantity'] ?? '1'),
                'va_type' => $it['va_type'] ?? ($src->va_type ?? $product->va_type),
                'va_value' => $it['va_value'] ?? ($src->va_value ?? $product->va_value),
                'making_type' => $it['making_type'] ?? ($src->making_type ?? $product->making_type),
                'making_value' => $it['making_value'] ?? ($src->making_value ?? $product->making_value),
                'stone_charge' => $it['stone_charge'] ?? ($tag ? $tag->stone_charge : $product->stone_charge),
                'hallmark_charge' => $it['hallmark_charge'] ?? $product->hallmark_charge,
                'other_charge' => $it['other_charge'] ?? '0',
                'discount_type' => $it['discount_type'] ?? 'none',
                'discount_value' => $it['discount_value'] ?? '0',
                'discount_on' => $it['discount_on'] ?? 'total',
                'tax_rate' => $product->taxRate?->rate ?? $this->defaultTaxRate(),
                'intra_state' => $intra,
                'tax_inclusive' => $taxInclusive,
            ];
            if (! Dec::gt($in['gross_weight'], '0')) {
                throw ValidationException::withMessages(["items.{$i}.gross_weight" => 'Enter the weight.']);
            }
            if (! $tag && Dec::lte($in['quantity'], '0')) {
                throw ValidationException::withMessages(["items.{$i}.quantity" => 'Quantity must be at least 1.']);
            }
            $calc = $this->engine->line($in);
            $out[] = [
                'calc' => $calc, 'product' => $product, 'tag' => $tag, 'rate' => $rate,
                'system_rate' => $systemRate, 'rate_overridden' => Dec::cmp($appliedRate, $systemRate) !== 0,
                'item_name' => trim((string) ($it['item_name'] ?? '')) ?: $product->name,
                'new_item' => $isNew ? ['cost_rate' => $this->newItemCostRate($it, $product)] : null,
            ];
        }

        return $out;
    }

    /**
     * Product for a Quick Sale item that is not in stock.
     * Preview: an unsaved product (nothing is written). Finalise: the matching bulk product
     * (same name, purity and category) is reused, otherwise a new one is created.
     */
    private function newItemProduct(array $it, int $i, bool $persist): Product
    {
        $name = trim((string) ($it['item_name'] ?? ''));
        if ($name === '') {
            throw ValidationException::withMessages(["items.{$i}.item_name" => 'Enter the item name for the new item.']);
        }
        $purity = \App\Models\Purity::where('is_active', true)->find($it['purity_id'] ?? 0);
        if (! $purity) {
            throw ValidationException::withMessages(["items.{$i}.purity_id" => 'Select the purity.']);
        }
        $category = \App\Models\Category::whereNull('parent_id')->where('metal_id', $purity->metal_id)->find($it['category_id'] ?? 0);
        if (! $category) {
            throw ValidationException::withMessages(["items.{$i}.category_id" => 'Select the category for the new item.']);
        }

        $existing = Product::with(['purity', 'taxRate'])
            ->where('stock_type', 'bulk')->where('status', 'active')
            ->where('purity_id', $purity->id)->where('category_id', $category->id)
            ->whereRaw('lower(name) = ?', [mb_strtolower($name)])
            ->orderBy('id')->first();
        if ($existing) {
            return $existing;
        }

        $attrs = [
            'name' => mb_substr($name, 0, 160), 'metal_id' => $purity->metal_id, 'category_id' => $category->id, 'purity_id' => $purity->id,
            'stock_type' => 'bulk', 'hsn_code' => $category->default_hsn ?: '7113',
            'va_type' => $it['va_type'] ?? 'percent', 'va_value' => $it['va_value'] ?? '0',
            'making_type' => $it['making_type'] ?? 'none', 'making_value' => $it['making_value'] ?? '0',
            'stone_charge' => '0', 'hallmark_charge' => '0', 'reorder_weight' => '0', 'reorder_qty' => 0, 'status' => 'active',
            'description' => 'Created from Quick Sale (item sold without stock entry).',
        ];
        if (! $persist) {
            $p = new Product($attrs);
            $p->setRelation('purity', $purity);
            $p->setRelation('taxRate', null);

            return $p;
        }

        $metal = strtoupper(substr((string) \App\Models\Metal::whereKey($purity->metal_id)->value('code'), 0, 1));
        $cat = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', (string) ($category->code ?: $category->name)), 0, 3));
        do {
            $sku = $metal.$cat.'-'.strtoupper(\Illuminate\Support\Str::random(5));
        } while (Product::withTrashed()->where('sku', $sku)->exists());

        $p = Product::create($attrs + ['sku' => $sku]);
        $this->audit->log('product.created', $p, null, ['source' => 'quick_sale_new_item'] + $attrs);

        return $p->load(['purity', 'taxRate']);
    }

    /** Cost per gram for a new (unstocked) item: entered cost rate, else today's buying rate, else 0. */
    private function newItemCostRate(array $it, Product $product): string
    {
        if (isset($it['cost_rate']) && $it['cost_rate'] !== '' && $it['cost_rate'] !== null) {
            return Dec::rate($it['cost_rate']);
        }
        $buy = $this->rates->resolve($product->purity, 'buy', $this->ctx->requireLocation());

        return $buy ? Dec::rate($buy['rate_per_gram']) : '0';
    }

    /** Discount & rate-override requirements vs the user's limits. */
    public function approvalNeeds(array $lines, User $user): array
    {
        $limits = $this->access->limits($user);
        $gross = array_reduce($lines, fn ($c, $l) => Dec::add($c, $l['calc']['gross_amount']), '0');
        $disc = array_reduce($lines, fn ($c, $l) => Dec::add($c, $l['calc']['discount_amount']), '0');
        $discPct = Dec::isZero($gross) ? '0' : Dec::round(Dec::mul(Dec::div($disc, $gross), '100'), 2);
        $maxOverride = '0';
        foreach ($lines as $l) {
            if ($l['rate_overridden']) {
                $pct = Dec::round(Dec::mul(Dec::div(Dec::abs(Dec::sub($l['calc']['rate'], $l['system_rate'])), $l['system_rate']), '100'), 2);
                $maxOverride = Dec::max($maxOverride, $pct);
            }
        }
        $canDiscount = $this->access->has($user, 'sales.discount');
        $canOverride = $this->access->has($user, 'sales.override_rate');

        return [
            'discount_percent' => $discPct,
            'discount_amount' => Dec::money($disc),
            'discount_needs_approval' => Dec::gt($disc, '0') && (! $canDiscount || Dec::gt($discPct, $limits['max_discount_percent'])),
            'rate_override_percent' => $maxOverride,
            'rate_override_needs_approval' => Dec::gt($maxOverride, '0') && (! $canOverride || Dec::gt($maxOverride, $limits['max_rate_override_percent'])),
            'limits' => $limits,
        ];
    }

    // =================================================================== preview

    public function preview(array $input, User $user): array
    {
        $loc = $this->location();
        $customer = ! empty($input['customer_id']) ? Customer::findOrFail($input['customer_id']) : null;
        $intra = $this->isIntraState($customer, $loc);
        $lines = $this->resolveLines($input['items'] ?? [], $intra, false, ($input['sale_type'] ?? 'standard') === 'quick');

        $exchangeCredit = '0';
        $exchangePreview = [];
        foreach ($input['exchange_items'] ?? [] as $ex) {
            $p = $this->exchange->valueItem($ex);
            $exchangePreview[] = $p;
            $exchangeCredit = Dec::add($exchangeCredit, $p['credit_amount']);
        }
        foreach ($input['exchange_ids'] ?? [] as $exId) {
            $exchangeCredit = Dec::add($exchangeCredit, $this->exchange->availableCredit(ExchangeTransaction::findOrFail($exId)));
        }
        $chits = [];
        if (! empty($input['chit_ids'])) {
            if (! $customer) {
                throw ValidationException::withMessages(['chit_ids' => 'Select the customer to redeem their chit.']);
            }
            $chits = $this->chits->lockForSale($input['chit_ids'], $customer, false);
        }
        [$totals, $chits] = $this->totalsWithChits($lines, $this->settings(), $exchangeCredit, $input['advance_applied'] ?? '0', $chits);
        $paid = ! empty($input['payments']) ? $this->payments->validateTenders($input['payments']) : '0.00';

        // Pool availability warnings (no locks in preview).
        $warnings = [];
        foreach ($lines as $l) {
            if (! $l['tag'] && ! $l['new_item']) {
                $pool = StockPool::where('location_id', $loc->id)->where('product_id', $l['product']->id)->first();
                if (! $pool || Dec::lt($pool->net_weight, $l['calc']['net_weight'])) {
                    $warnings[] = "Only ".($pool?->net_weight ?? '0')." g of {$l['product']->name} in stock.";
                }
            }
        }

        return [
            'intra_state' => $intra,
            'lines' => array_map(fn ($l) => $l['calc'] + [
                'item_name' => $l['item_name'], 'product_id' => $l['product']->id, 'new_item' => (bool) $l['new_item'], 'product_tag_id' => $l['tag']?->id,
                'purity_label' => $l['product']->purity->label, 'system_rate' => $l['system_rate'], 'rate_overridden' => $l['rate_overridden'],
                'metal_rate_id' => $l['rate']['metal_rate_id'], 'rate_source' => $l['rate']['source'],
            ], $lines),
            'exchange_items' => $exchangePreview,
            'chits' => $this->chitSummary($chits),
            'totals' => $totals,
            'paid' => $paid,
            'balance' => Dec::money(Dec::sub(Dec::max($totals['net_payable'], '0'), $paid)),
            'approvals' => $this->approvalNeeds($lines, $user),
            'warnings' => $warnings,
        ];
    }

    // =================================================================== hold / quotation

    public function saveDraft(array $input, User $user, string $status): Sale
    {
        return DB::transaction(function () use ($input, $user, $status) {
            $loc = $this->location();
            $customer = ! empty($input['customer_id']) ? Customer::findOrFail($input['customer_id']) : null;
            $intra = $this->isIntraState($customer, $loc);
            $lines = $this->resolveLines($input['items'] ?? [], $intra, false);
            $totals = $this->engine->invoice(array_column($lines, 'calc'), ['rounding_step' => $this->settings()['rounding_step'] ?? '1']);

            if (! empty($input['from_sale_id'])) {
                $this->closeDraft((int) $input['from_sale_id']);
            }
            $sale = Sale::create(array_merge($this->totalsColumns($totals), [
                'sale_type' => $input['sale_type'] ?? 'standard',
                'status' => $status,
                'quotation_number' => $status === 'quotation' ? $this->numbers->next('quotation') : null,
                'customer_id' => $customer?->id,
                'intra_state' => $intra,
                'notes' => $input['notes'] ?? null,
                'valid_until' => $status === 'quotation' ? now('Asia/Kolkata')->addDays((int) ($input['valid_days'] ?? 7))->toDateString() : null,
                'calc_snapshot' => ['input' => $input],
                'created_by' => $user->id,
                'net_payable' => $totals['invoice_total'],
                'balance_due' => '0',
            ]));
            $this->storeItems($sale, $lines, false);
            $this->audit->log("sale.{$status}", $sale, null, ['total' => $sale->invoice_total]);

            return $sale;
        });
    }

    private function closeDraft(int $saleId): void
    {
        $d = Sale::atCurrentLocation()->whereKey($saleId)->lockForUpdate()->first();
        if ($d && in_array($d->status, ['held', 'quotation', 'draft'], true)) {
            $d->forceFill(['status' => 'converted'])->save();
        }
    }

    // =================================================================== finalise

    public function finalize(array $input, User $user): Sale
    {
        if (($input['sale_type'] ?? 'standard') === 'quick' && ! $this->access->has($user, 'sales.quick_sale')) {
            throw new AuthorizationException('You do not have permission for Quick Sale.');
        }

        return DB::transaction(function () use ($input, $user) {
            $loc = $this->location();
            $settings = $this->settings();
            $customer = ! empty($input['customer_id'])
                ? Customer::whereKey($input['customer_id'])->lockForUpdate()->firstOrFail()
                : $this->walkInCustomer();
            $intra = $this->isIntraState($customer, $loc);

            // 1. Lines with stock locks.
            $lines = $this->resolveLines($input['items'] ?? [], $intra, true, ($input['sale_type'] ?? 'standard') === 'quick');
            if (! $lines) {
                throw ValidationException::withMessages(['items' => 'Add at least one item.']);
            }

            // 2. Rate snapshot & approvals.
            $needs = $this->approvalNeeds($lines, $user);

            // 3. Create the sale shell so approvals / exchange can reference it.
            $sale = Sale::create([
                'sale_type' => $input['sale_type'] ?? 'standard',
                'status' => 'draft',
                'customer_id' => $customer->id,
                'customer_snapshot' => $customer->only(['name', 'mobile', 'address', 'gstin', 'state_code', 'pan']),
                'place_of_supply' => $customer->state_code ?: ($customer->gstin ? substr($customer->gstin, 0, 2) : $loc->state_code),
                'intra_state' => $intra,
                'notes' => $input['notes'] ?? null,
                'created_by' => $user->id,
                'converted_from_id' => $input['from_sale_id'] ?? null,
            ]);
            if ($needs['discount_needs_approval']) {
                $this->approvals->consumeToken($input['approvals']['discount'] ?? null, 'discount', $needs['discount_percent'], $sale);
            }
            if ($needs['rate_override_needs_approval']) {
                $this->approvals->consumeToken($input['approvals']['rate_override'] ?? null, 'rate_override', $needs['rate_override_percent'], $sale);
            }

            // 4. Exchange (inline items and/or previously approved standalone exchanges).
            $exchangeCredit = '0';
            $exchanges = [];
            if (! empty($input['exchange_items'])) {
                $ex = $this->exchange->createInline($customer, $input['exchange_items'], $input['exchange_meta'] ?? [], $sale, $user);
                $exchanges[] = $ex;
                $exchangeCredit = Dec::add($exchangeCredit, $ex->credit_amount);
            }
            foreach ($input['exchange_ids'] ?? [] as $exId) {
                $ex = ExchangeTransaction::atCurrentLocation()->whereKey($exId)->lockForUpdate()->firstOrFail();
                if ((int) $ex->customer_id !== $customer->id) {
                    throw ValidationException::withMessages(['exchange_ids' => "Exchange {$ex->exchange_number} belongs to another customer."]);
                }
                $exchanges[] = $ex;
                $exchangeCredit = Dec::add($exchangeCredit, $this->exchange->availableCredit($ex));
            }

            // 5. Chit memberships (locked) + totals.
            $chits = ! empty($input['chit_ids']) ? $this->chits->lockForSale($input['chit_ids'], $customer, true) : [];
            $advance = Dec::money($input['advance_applied'] ?? '0');
            [$totals, $chits] = $this->totalsWithChits($lines, $settings, $exchangeCredit, $advance, $chits);
            if (Dec::gt($advance, '0') && $customer->is_walk_in) {
                throw ValidationException::withMessages(['advance_applied' => 'Select the customer to use their advance.']);
            }
            if (Dec::gt($advance, Dec::max(Dec::sub(Dec::sub($totals['invoice_total'], $exchangeCredit), $totals['chit_applied']), '0'))) {
                throw ValidationException::withMessages(['advance_applied' => 'Advance used cannot exceed the amount payable.']);
            }

            // 6. Settlement validation.
            $tenders = $input['payments'] ?? [];
            $paid = $tenders ? $this->payments->validateTenders($tenders) : '0.00';
            $net = $totals['net_payable'];
            $excess = '0.00';
            $balanceDue = '0.00';
            if (Dec::isNeg($net)) {
                if ($tenders) {
                    throw ValidationException::withMessages(['payments' => 'No payment is due – the exchange credit exceeds the bill.']);
                }
                $excess = Dec::money(Dec::abs($net));
                $settle = $input['excess_settlement'] ?? null;
                if (! in_array($settle, ['payout', 'advance'], true)) {
                    throw ValidationException::withMessages(['excess_settlement' => "Exchange credit exceeds the bill by ₹{$excess}. Choose cash payout or keep as customer advance."]);
                }
                if ($settle === 'advance' && $customer->is_walk_in) {
                    throw ValidationException::withMessages(['excess_settlement' => 'Select a customer to keep the excess as advance.']);
                }
                if ($settle === 'payout' && ! $this->access->has($user, 'exchange.payout')) {
                    throw new AuthorizationException('You are not allowed to pay out cash for old metal.');
                }
            } else {
                if (Dec::gt($paid, $net)) {
                    throw ValidationException::withMessages(['payments' => "Payment ₹{$paid} is more than the amount due ₹{$net}. Enter the exact amount (give change separately)."]);
                }
                $balanceDue = Dec::money(Dec::sub($net, $paid));
                if (Dec::gt($balanceDue, '0')) {
                    if (empty($input['allow_credit'])) {
                        throw ValidationException::withMessages(['payments' => "₹{$balanceDue} is still due. Collect full payment or mark as credit sale."]);
                    }
                    if ($customer->is_walk_in) {
                        throw ValidationException::withMessages(['customer_id' => 'Credit sale needs a registered customer.']);
                    }
                    $newBalance = Dec::add($customer->balance, $balanceDue);
                    if (Dec::gt($customer->credit_limit, '0') && Dec::gt($newBalance, $customer->credit_limit)) {
                        throw ValidationException::withMessages(['payments' => "Credit limit ₹{$customer->credit_limit} exceeded (outstanding would be ₹{$newBalance})."]);
                    }
                }
            }

            // 7. Persist sale.
            $sale->forceFill(array_merge($this->totalsColumns($totals), [
                'status' => 'finalized',
                'invoice_number' => $this->numbers->next('sale'),
                'paid_amount' => $paid,
                'balance_due' => $balanceDue,
                'excess_amount' => $excess,
                'excess_settlement' => Dec::gt($excess, '0') ? $input['excess_settlement'] : null,
                'finalized_at' => now(),
                'rate_snapshot' => collect($lines)->map(fn ($l) => $l['rate'])->unique('metal_rate_id')->values()->all(),
                'calc_snapshot' => ['totals' => $totals, 'approvals' => $needs, 'chits' => $this->chitSummary($chits), 'engine' => 'v1'],
            ]))->save();

            // 8. Items + stock out (COGS from actual cost).
            $newStockCost = '0';
            $cogs = $this->storeItems($sale, $lines, true, $newStockCost);
            $sale->forceFill(['cogs_amount' => $cogs])->save();
            if (Dec::gt($newStockCost, '0')) {
                // Items sold without a stock entry: their cost comes into stock as opening stock first.
                $this->journal->post("Stock brought in for {$sale->invoice_number} (Quick Sale, not in stock)", 'sale', $sale->id,
                    [['1200', $newStockCost, '0', 'Opening stock (sold via Quick Sale)'], ['3000', '0', $newStockCost]]);
            }

            // 9. Customer ledger, exchange application, advances, payments.
            $this->ledger->customer($customer->id, 'sale', $sale->invoice_total, '0', 'sale', $sale->id, "Invoice {$sale->invoice_number}");
            $toApply = Dec::min($exchangeCredit, $sale->invoice_total);
            foreach ($exchanges as $ex) {
                $applied = $this->exchange->applyToSale($ex, $sale, $toApply);
                $toApply = Dec::sub($toApply, $applied);
            }
            if (Dec::gt(Dec::min($exchangeCredit, $sale->invoice_total), '0')) {
                $this->ledger->customer($customer->id, 'exchange_credit', '0', Dec::min($exchangeCredit, $sale->invoice_total), 'sale', $sale->id, 'Old metal exchange credit');
            }
            if (Dec::gt($advance, '0')) {
                $this->ledger->customerAdvance($customer->id, Dec::neg($advance), 'sale', $sale->id, "Advance used on {$sale->invoice_number}");
                $this->ledger->customer($customer->id, 'advance_applied', '0', $advance, 'sale', $sale->id, 'Advance adjusted');
            }
            foreach ($chits as $c) {
                $this->chits->redeem($c, $sale);
            }
            $paymentRows = [];
            foreach ($tenders as $t) {
                $p = $this->payments->record([
                    'direction' => 'in', 'purpose' => 'sale', 'method' => $t['method'], 'amount' => $t['amount'],
                    'reference_no' => $t['reference_no'] ?? null, 'customer_id' => $customer->id,
                    'reference_type' => 'sale', 'reference_id' => $sale->id, 'allocate_to' => ['sale', $sale->id],
                ]);
                $paymentRows[] = $p;
                $this->ledger->customer($customer->id, 'payment', '0', $p->amount, 'payment', $p->id, strtoupper($p->method)." received – {$sale->invoice_number}");
            }
            if (Dec::gt($excess, '0')) {
                foreach ($exchanges as $ex) {
                    $this->exchange->settleExcess($ex, $input['excess_settlement'], $excess, $customer, $sale);
                }
            }

            // 10. Journal: revenue, tax, settlement, COGS.
            $this->postSaleJournal($sale, $paymentRows, Dec::min($exchangeCredit, $sale->invoice_total), $advance);

            if (! empty($input['from_sale_id'])) {
                $this->closeDraft((int) $input['from_sale_id']);
            }

            // Loyalty
            if (($settings['loyalty']['enabled'] ?? false) && ! $customer->is_walk_in) {
                $pts = (int) Dec::round(Dec::div(Dec::mul($sale->taxable_amount, $settings['loyalty']['points_per_1000'] ?? 1), '1000'), 0);
                $customer->increment('loyalty_points', $pts);
            }

            $this->audit->log('sale.finalized', $sale, null, [
                'invoice' => $sale->invoice_number, 'total' => $sale->invoice_total, 'discount' => $sale->discount_amount,
                'rate_overridden' => $needs['rate_override_percent'], 'type' => $sale->sale_type,
            ]);

            return $sale->fresh(['items', 'customer']);
        });
    }

    private function totalsColumns(array $t): array
    {
        return [
            'total_gross_weight' => $t['total_gross_weight'], 'total_net_weight' => $t['total_net_weight'],
            'metal_value' => $t['metal_value'], 'va_amount' => $t['va_amount'], 'making_amount' => $t['making_amount'],
            'stone_charge' => $t['stone_charge'], 'other_charges' => $t['other_charges'], 'gross_amount' => $t['gross_amount'],
            'discount_amount' => $t['discount_amount'], 'taxable_amount' => $t['taxable_amount'],
            'cgst_amount' => $t['cgst_amount'], 'sgst_amount' => $t['sgst_amount'], 'igst_amount' => $t['igst_amount'],
            'tax_amount' => $t['tax_amount'], 'round_off' => $t['round_off'], 'invoice_total' => $t['invoice_total'],
            'exchange_credit' => $t['exchange_credit'], 'advance_applied' => $t['advance_applied'], 'chit_applied' => $t['chit_applied'] ?? '0',
            'net_payable' => Dec::max($t['net_payable'], '0'),
        ];
    }

    /** Persist items; when $stock = true deduct inventory and return total COGS. */
    private function storeItems(Sale $sale, array $lines, bool $stock, string &$newStockCost = '0'): string
    {
        $cogs = '0';
        foreach ($lines as $n => $l) {
            $c = $l['calc'];
            $p = $l['product'];
            $ref = ['reference_type' => 'sale', 'reference_id' => $sale->id];
            $cost = '0';
            $poolId = null;
            if ($stock) {
                if ($l['new_item']) {
                    // Not in stock: bring the weight in (opening, at cost) and sell it in the same bill.
                    $w = ['quantity' => $c['quantity'], 'gross_weight' => $c['gross_weight'], 'net_weight' => $c['net_weight'], 'fine_weight' => $c['fine_weight']];
                    $inCost = Dec::money(Dec::mul($c['net_weight'], $l['new_item']['cost_rate']));
                    $this->inventory->addToPool($p, (int) $sale->location_id, $w, $inCost, 'opening', $ref + ['notes' => 'Quick Sale item not in stock']);
                    $newStockCost = Dec::money(Dec::add($newStockCost, $inCost));
                }
                if ($l['tag']) {
                    $cost = $l['tag']->cost_amount;
                    $this->inventory->tagOut($l['tag'], 'sold', 'sale_out', $ref);
                } else {
                    $r = $this->inventory->takeFromPool($p, (int) $sale->location_id, $c, 'sale_out', $ref);
                    $cost = $r['cost_amount'];
                    $poolId = $r['stock_pool_id'];
                }
                $cogs = Dec::add($cogs, $cost);
            }
            SaleItem::create([
                'sale_id' => $sale->id, 'line_no' => $n + 1, 'product_id' => $p->id,
                'product_tag_id' => $l['tag']?->id, 'stock_pool_id' => $poolId,
                'item_name' => $l['item_name'], 'metal_id' => $p->metal_id, 'purity_id' => $p->purity_id,
                'category_id' => $p->category_id, 'purity_label' => $p->purity->label, 'fineness' => $p->purity->fineness,
                'hsn_code' => $p->hsn_code, 'huid' => $l['tag']?->huid,
                'quantity' => $c['quantity'], 'gross_weight' => $c['gross_weight'], 'stone_weight' => $c['stone_weight'],
                'other_weight' => $c['other_weight'], 'net_weight' => $c['net_weight'], 'fine_weight' => $c['fine_weight'],
                'rate' => $c['rate'], 'metal_rate_id' => $l['rate']['metal_rate_id'], 'system_rate' => $l['system_rate'],
                'rate_overridden' => $l['rate_overridden'], 'metal_value' => $c['metal_value'],
                'va_type' => $c['va_type'], 'va_value' => $c['va_value'], 'va_percent' => $c['va_percent'],
                'va_weight' => $c['va_weight'], 'va_amount' => $c['va_amount'],
                'making_type' => $c['making_type'], 'making_value' => $c['making_value'], 'making_amount' => $c['making_amount'],
                'stone_charge' => $c['stone_charge'], 'hallmark_charge' => $c['hallmark_charge'], 'other_charge' => $c['other_charge'],
                'gross_amount' => $c['gross_amount'], 'discount_type' => $c['discount_type'], 'discount_value' => $c['discount_value'],
                'discount_on' => $c['discount_on'], 'discount_amount' => $c['discount_amount'],
                'taxable_amount' => $c['taxable_amount'], 'tax_rate' => $c['tax_rate'], 'cgst_amount' => $c['cgst_amount'],
                'sgst_amount' => $c['sgst_amount'], 'igst_amount' => $c['igst_amount'], 'tax_amount' => $c['tax_amount'],
                'line_total' => $c['line_total'], 'cost_amount' => Dec::money($cost),
            ]);
        }

        return Dec::money($cogs);
    }

    private function postSaleJournal(Sale $sale, array $payments, string $exchangeApplied, string $advance): void
    {
        $lines = [
            ['1100', $sale->invoice_total, '0', 'Invoice receivable'],
            ['4000', '0', $sale->taxable_amount, 'Sales'],
            ['2201', '0', $sale->cgst_amount], ['2202', '0', $sale->sgst_amount], ['2203', '0', $sale->igst_amount],
            ['4900', '0', $sale->round_off, 'Round off'],
        ];
        foreach ($payments as $p) {
            $lines[] = [JournalService::METHOD_ACCOUNT[$p->method], $p->amount, '0', strtoupper($p->method)];
            $lines[] = ['1100', '0', $p->amount];
        }
        if (Dec::gt($exchangeApplied, '0')) {
            // Old metal purchase settles the receivable (separate from discounts).
            $lines[] = ['1210', $exchangeApplied, '0', 'Old metal received'];
            $lines[] = ['1100', '0', $exchangeApplied];
        }
        if (Dec::gt($advance, '0')) {
            $lines[] = ['2100', $advance, '0', 'Advance adjusted'];
            $lines[] = ['1100', '0', $advance];
        }
        $lines[] = ['5000', $sale->cogs_amount, '0', 'COGS'];
        $lines[] = ['1200', '0', $sale->cogs_amount];
        $this->journal->post("Sale {$sale->invoice_number}", 'sale', $sale->id, $lines);
    }

    public function walkInCustomer(): Customer
    {
        return Customer::where('is_walk_in', true)->first()
            ?? Customer::create(['name' => 'Walk-in Customer', 'is_walk_in' => true, 'customer_type' => 'retail']);
    }

    // =================================================================== cancellation

    /** Request or perform cancellation. Returns ['status' => 'cancelled'|'pending', ...]. */
    public function requestCancel(Sale $sale, string $reason, User $user, ?int $approvalId = null): array
    {
        if ($sale->status !== 'finalized') {
            throw ValidationException::withMessages(['status' => 'Only finalised invoices without returns can be cancelled.']);
        }
        if ($this->access->has($user, 'sales.cancel')) {
            return ['status' => 'cancelled', 'sale' => $this->cancel($sale, $reason, $user)];
        }
        if ($approvalId) {
            return DB::transaction(function () use ($sale, $reason, $user, $approvalId) {
                $this->approvals->consumeToken($approvalId, 'sale_cancel', '0', $sale, fn ($r) => (int) ($r->payload['sale_id'] ?? 0) === $sale->id);

                return ['status' => 'cancelled', 'sale' => $this->cancel($sale, $reason, $user)];
            });
        }
        $req = $this->approvals->request('sale_cancel', "Cancel invoice {$sale->invoice_number} (₹{$sale->invoice_total})", $reason,
            ['sale_id' => $sale->id], $sale, $sale->invoice_total);

        return ['status' => 'pending', 'approval' => $req];
    }

    public function cancel(Sale $sale, string $reason, User $actor): Sale
    {
        return DB::transaction(function () use ($sale, $reason, $actor) {
            $sale = Sale::whereKey($sale->id)->lockForUpdate()->firstOrFail();
            if ($sale->status !== 'finalized') {
                throw ValidationException::withMessages(['status' => 'Invoice can no longer be cancelled.']);
            }
            $ref = ['reference_type' => 'sale_cancel', 'reference_id' => $sale->id, 'notes' => 'Invoice cancelled'];
            foreach ($sale->items()->get() as $item) {
                $product = Product::findOrFail($item->product_id);
                if ($item->product_tag_id) {
                    $tag = ProductTag::whereKey($item->product_tag_id)->lockForUpdate()->firstOrFail();
                    $this->inventory->tagIn($tag, (int) $sale->location_id, 'sale_return', $ref);
                } else {
                    $this->inventory->addToPool($product, (int) $sale->location_id, $item->only(['quantity', 'gross_weight', 'net_weight', 'fine_weight']), $item->cost_amount, 'sale_return', $ref);
                }
            }

            // Money: refund every tender (cash refunds need an open register), exchange credit & advance → customer advance.
            $refunds = [];
            foreach (\App\Models\Payment::where('reference_type', 'sale')->where('reference_id', $sale->id)->where('direction', 'in')->where('status', 'completed')->get() as $p) {
                $refunds[] = $r = $this->payments->record([
                    'direction' => 'out', 'purpose' => 'refund', 'method' => $p->method, 'amount' => $p->amount,
                    'reference_no' => $p->reference_no, 'customer_id' => $p->customer_id, 'reference_type' => 'sale', 'reference_id' => $sale->id,
                    'notes' => "Refund on cancellation of {$sale->invoice_number}",
                ]);
                $r->forceFill(['reversal_of_id' => $p->id])->save();
                $p->forceFill(['status' => 'reversed'])->save();
            }
            $creditBack = Dec::add(Dec::min($sale->exchange_credit, $sale->invoice_total), $sale->advance_applied);
            if (Dec::gt($creditBack, '0')) {
                $this->ledger->customerAdvance((int) $sale->customer_id, $creditBack, 'sale_cancel', $sale->id, "Exchange/advance credit returned from {$sale->invoice_number}");
            }
            $this->ledger->customer((int) $sale->customer_id, 'sale_cancel', '0', $sale->invoice_total, 'sale', $sale->id, "Cancelled {$sale->invoice_number}");
            foreach ($refunds as $r) {
                $this->ledger->customer((int) $sale->customer_id, 'refund', $r->amount, '0', 'payment', $r->id, 'Refund on cancellation');
            }
            if (Dec::gt($creditBack, '0')) {
                $this->ledger->customer((int) $sale->customer_id, 'credit_to_advance', $creditBack, '0', 'sale', $sale->id, 'Credit moved to advance');
            }

            // Journal: reverse the original postings.
            $lines = [
                ['1100', '0', $sale->invoice_total], ['4000', $sale->taxable_amount, '0'],
                ['2201', $sale->cgst_amount, '0'], ['2202', $sale->sgst_amount, '0'], ['2203', $sale->igst_amount, '0'],
                ['4900', $sale->round_off, '0'],
                ['1200', $sale->cogs_amount, '0'], ['5000', '0', $sale->cogs_amount],
            ];
            foreach ($refunds as $r) {
                $lines[] = ['1100', $r->amount, '0'];
                $lines[] = [JournalService::METHOD_ACCOUNT[$r->method], '0', $r->amount];
            }
            if (Dec::gt($creditBack, '0')) {
                $lines[] = ['1100', $creditBack, '0'];
                $lines[] = ['2100', '0', $creditBack, 'Credit to customer advance'];
            }
            $this->journal->post("Cancellation {$sale->invoice_number}", 'sale_cancel', $sale->id, $lines, (int) $sale->location_id);
            // Chit memberships redeemed on this bill go back to the customer (separate balanced entry).
            $this->chits->reverseRedemption($sale);

            $sale->forceFill(['status' => 'cancelled', 'cancelled_by' => $actor->id, 'cancelled_at' => now(), 'cancel_reason' => $reason, 'balance_due' => '0'])->save();
            $this->audit->log('sale.cancelled', $sale, ['status' => 'finalized'], ['status' => 'cancelled'], $reason);

            return $sale;
        });
    }

    // =================================================================== collections

    /** Collect a due payment against a credit invoice. */
    public function collectDue(Sale $sale, array $tenders, User $user): Sale
    {
        return DB::transaction(function () use ($sale, $tenders) {
            $sale = Sale::whereKey($sale->id)->lockForUpdate()->firstOrFail();
            $amount = $this->payments->validateTenders($tenders);
            if (Dec::gt($amount, $sale->balance_due)) {
                throw ValidationException::withMessages(['payments' => "Only ₹{$sale->balance_due} is due on this invoice."]);
            }
            $lines = [];
            foreach ($tenders as $t) {
                $p = $this->payments->record([
                    'direction' => 'in', 'purpose' => 'receipt', 'method' => $t['method'], 'amount' => $t['amount'],
                    'reference_no' => $t['reference_no'] ?? null, 'customer_id' => $sale->customer_id,
                    'reference_type' => 'sale', 'reference_id' => $sale->id, 'allocate_to' => ['sale', $sale->id],
                ]);
                $this->ledger->customer((int) $sale->customer_id, 'payment', '0', $p->amount, 'payment', $p->id, "Due collected – {$sale->invoice_number}");
                $lines[] = [JournalService::METHOD_ACCOUNT[$p->method], $p->amount, '0'];
                $lines[] = ['1100', '0', $p->amount];
            }
            $sale->forceFill(['paid_amount' => Dec::money(Dec::add($sale->paid_amount, $amount)), 'balance_due' => Dec::money(Dec::sub($sale->balance_due, $amount))])->save();
            $this->journal->post("Receipt for {$sale->invoice_number}", 'sale', $sale->id, $lines);
            $this->audit->log('sale.payment_collected', $sale, null, ['amount' => $amount]);

            return $sale;
        });
    }
}
