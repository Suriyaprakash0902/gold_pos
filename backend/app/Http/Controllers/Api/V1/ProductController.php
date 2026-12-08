<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductTag;
use App\Models\Purity;
use App\Models\StockPool;
use App\Services\Audit\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProductController extends ApiController
{
    public function __construct(private AuditService $audit) {}

    private function present(Product $p, bool $cost): array
    {
        $a = $p->only(['id', 'name', 'sku', 'barcode', 'metal_id', 'category_id', 'subcategory_id', 'purity_id', 'tax_rate_id', 'supplier_id',
            'hsn_code', 'stock_type', 'va_type', 'va_value', 'making_type', 'making_value', 'stone_charge', 'hallmark_charge',
            'hallmark_required', 'reorder_weight', 'reorder_qty', 'description', 'image_path', 'status']);
        $a['metal'] = $p->relationLoaded('metal') ? $p->metal?->only(['id', 'code', 'name']) : null;
        $a['purity'] = $p->relationLoaded('purity') ? $p->purity?->only(['id', 'label', 'fineness']) : null;
        $a['category'] = $p->relationLoaded('category') ? $p->category?->only(['id', 'name']) : null;
        $a['subcategory'] = $p->relationLoaded('subcategory') ? $p->subcategory?->only(['id', 'name']) : null;
        foreach (['stock_qty', 'stock_gross', 'stock_net', 'stock_fine'] as $k) {
            if (isset($p->{$k})) {
                $a[$k] = $p->{$k};
            }
        }
        if ($cost && isset($p->stock_cost)) {
            $a['stock_cost'] = $p->stock_cost;
        }

        return $a;
    }

    public function index(Request $r): JsonResponse
    {
        $this->authorizePerm('products.view', 'sales.create', 'inventory.view');
        $loc = $this->ctx()->locationId() ?? 0;
        $q = Product::query()->with(['metal:id,code,name', 'purity:id,label,fineness', 'category:id,name', 'subcategory:id,name'])
            ->leftJoin('inventory_balances as ib', fn ($j) => $j->on('ib.product_id', '=', 'products.id')->where('ib.location_id', $loc))
            ->select('products.*', DB::raw('COALESCE(ib.quantity,0) AS stock_qty'), DB::raw('COALESCE(ib.gross_weight,0) AS stock_gross'),
                DB::raw('COALESCE(ib.net_weight,0) AS stock_net'), DB::raw('COALESCE(ib.fine_weight,0) AS stock_fine'), DB::raw('COALESCE(ib.cost_amount,0) AS stock_cost'))
            ->when($r->query('q'), function ($q, $s) {
                $s = trim($s);
                $q->where(fn ($q) => $q->where('products.name', 'ilike', "%{$s}%")->orWhere('products.sku', 'ilike', "{$s}%")->orWhere('products.barcode', $s));
            })
            ->when($r->query('metal_id'), fn ($q, $v) => $q->where('products.metal_id', $v))
            ->when($r->query('category_id'), fn ($q, $v) => $q->where(fn ($q) => $q->where('products.category_id', $v)->orWhere('products.subcategory_id', $v)))
            ->when($r->query('purity_id'), fn ($q, $v) => $q->where('products.purity_id', $v))
            ->when($r->query('supplier_id'), fn ($q, $v) => $q->where('products.supplier_id', $v))
            ->when($r->query('stock_type'), fn ($q, $v) => $q->where('products.stock_type', $v))
            ->when($r->query('status'), fn ($q, $v) => $q->where('products.status', $v))
            ->when($r->query('in_stock') === '1', fn ($q) => $q->where('ib.quantity', '>', 0))
            ->when($r->query('low_stock') === '1', fn ($q) => $q->whereRaw('(COALESCE(ib.net_weight,0) < products.reorder_weight OR COALESCE(ib.quantity,0) < products.reorder_qty)'));
        $cost = $this->can('products.view_cost');

        return $this->page($q, $r, fn ($p) => $this->present($p, $cost), ['id', 'name', 'sku'], 'name');
    }

    public function show(Product $product): JsonResponse
    {
        $this->authorizePerm('products.view', 'sales.create', 'inventory.view');
        $product->load(['metal:id,code,name', 'purity:id,label,fineness', 'category:id,name', 'subcategory:id,name', 'supplier:id,name', 'taxRate:id,name,rate']);
        $cost = $this->can('products.view_cost');
        $data = $this->present($product, $cost);
        $data['stock'] = DB::table('inventory_balances as ib')->join('business_locations as l', 'l.id', '=', 'ib.location_id')
            ->where('ib.product_id', $product->id)->whereIn('ib.location_id', $this->ctx()->allowedLocationIds() ?: [0])
            ->get(['l.id as location_id', 'l.name as location', 'ib.quantity', 'ib.gross_weight', 'ib.net_weight', 'ib.fine_weight'] + ($cost ? [6 => 'ib.cost_amount'] : []));

        return $this->ok($data);
    }

    private function rules(Request $r, ?Product $p = null): array
    {
        $tid = $this->ctx()->tenantId();
        $metal = $r->input('metal_id', $p?->metal_id);

        return [
            'name' => ['required', 'string', 'max:160'],
            'sku' => ['nullable', 'string', 'max:40', Rule::unique('products')->where('tenant_id', $tid)->ignore($p?->id)],
            'barcode' => ['nullable', 'string', 'max:60', Rule::unique('products')->where('tenant_id', $tid)->whereNull('deleted_at')->ignore($p?->id)],
            'metal_id' => ['required', Rule::exists('metals', 'id')->where('tenant_id', $tid)],
            'category_id' => ['required', Rule::exists('categories', 'id')->where('tenant_id', $tid)->where('metal_id', $metal)->whereNull('parent_id')],
            'subcategory_id' => ['nullable', Rule::exists('categories', 'id')->where('tenant_id', $tid)->where('metal_id', $metal)->where('parent_id', $r->input('category_id'))],
            'purity_id' => ['required', Rule::exists('purities', 'id')->where('tenant_id', $tid)->where('metal_id', $metal)->where('is_active', true)],
            'tax_rate_id' => ['nullable', Rule::exists('tax_rates', 'id')->where('tenant_id', $tid)],
            'supplier_id' => ['nullable', Rule::exists('suppliers', 'id')->where('tenant_id', $tid)],
            'hsn_code' => ['nullable', 'string', 'max:10'],
            'stock_type' => [$p ? 'sometimes' : 'required', Rule::in(['tagged', 'bulk'])],
            'va_type' => ['required', Rule::in(['none', 'percent', 'grams', 'fixed'])],
            'va_value' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'making_type' => ['required', Rule::in(['none', 'fixed', 'per_gram', 'percent_metal', 'percent_metal_va'])],
            'making_value' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'stone_charge' => ['nullable', 'numeric', 'min:0'],
            'hallmark_charge' => ['nullable', 'numeric', 'min:0'],
            'hallmark_required' => ['boolean'],
            'reorder_weight' => ['nullable', 'numeric', 'min:0'],
            'reorder_qty' => ['nullable', 'integer', 'min:0'],
            'description' => ['nullable', 'string', 'max:2000'],
            'status' => ['nullable', Rule::in(['active', 'inactive'])],
        ];
    }

    public function store(Request $r): JsonResponse
    {
        $this->authorizePerm('products.create');
        $d = $r->validate($this->rules($r));
        $d['sku'] = $d['sku'] ?? $this->nextSku($d['metal_id'], $d['category_id']);
        $d['hsn_code'] = $d['hsn_code'] ?? (Category::find($d['category_id'])?->default_hsn ?? '7113');
        $d = array_map(fn ($v) => $v ?? null, $d);
        foreach (['va_value', 'making_value', 'stone_charge', 'hallmark_charge', 'reorder_weight'] as $k) {
            $d[$k] = $d[$k] ?? '0';
        }
        $d['reorder_qty'] = $d['reorder_qty'] ?? 0;
        $d['status'] = $d['status'] ?? 'active';
        $p = Product::create($d);
        $this->audit->log('product.created', $p, null, $d);

        return $this->ok($this->present($p->load(['metal', 'purity', 'category', 'subcategory']), false), 201);
    }

    public function update(Request $r, Product $product): JsonResponse
    {
        $this->authorizePerm('products.update');
        $d = $r->validate($this->rules($r, $product));
        $hasStock = DB::table('inventory_balances')->where('product_id', $product->id)->where('quantity', '>', 0)->exists()
            || ProductTag::withoutGlobalScope('location')->where('product_id', $product->id)->exists();
        if ($hasStock) {
            foreach (['metal_id', 'purity_id', 'stock_type'] as $k) {
                if (isset($d[$k]) && (string) $d[$k] !== (string) $product->{$k}) {
                    throw ValidationException::withMessages([$k => 'Metal, purity and stock type cannot change once stock exists.']);
                }
            }
        }
        unset($d['stock_type']);
        $old = $product->toArray();
        $product->fill(array_filter($d, fn ($v) => $v !== null) + ['sku' => $product->sku])->save();
        $this->audit->log('product.updated', $product, $old, $product->toArray());

        return $this->ok($this->present($product->load(['metal', 'purity', 'category', 'subcategory']), false));
    }

    public function destroy(Product $product): JsonResponse
    {
        $this->authorizePerm('products.delete');
        if (DB::table('inventory_balances')->where('product_id', $product->id)->where('quantity', '>', 0)->exists()) {
            abort(422, 'Product has stock. Deactivate it instead.');
        }
        $product->delete();
        $this->audit->log('product.deleted', $product);

        return response()->json(['message' => 'Product deleted.']);
    }

    public function duplicate(Product $product): JsonResponse
    {
        $this->authorizePerm('products.create');
        $copy = $product->replicate(['sku', 'barcode']);
        $copy->name = $product->name.' (copy)';
        $copy->sku = $this->nextSku($product->metal_id, $product->category_id);
        $copy->barcode = null;
        $copy->save();
        $this->audit->log('product.duplicated', $copy, null, ['from' => $product->id]);

        return $this->ok($this->present($copy->load(['metal', 'purity', 'category', 'subcategory']), false), 201);
    }

    private function nextSku(int $metalId, int $categoryId): string
    {
        $metal = strtoupper(substr((string) \App\Models\Metal::whereKey($metalId)->value('code'), 0, 1));
        $cat = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', (string) (Category::whereKey($categoryId)->value('code') ?: Category::whereKey($categoryId)->value('name'))), 0, 3));
        do {
            $sku = $metal.$cat.'-'.strtoupper(Str::random(5));
        } while (Product::withTrashed()->where('sku', $sku)->exists());

        return $sku;
    }

    /** POS barcode / tag scan: tag at current location first, then bulk product barcode/SKU. */
    public function lookup(Request $r): JsonResponse
    {
        $this->authorizePerm('sales.create', 'inventory.view', 'products.view');
        $code = trim((string) $r->query('code'));
        if ($code === '') {
            abort(422, 'Scan or type a code.');
        }
        $loc = $this->ctx()->requireLocation();
        $tag = ProductTag::with('product.purity:id,label,fineness', 'product.metal:id,code,name', 'product.category:id,name')
            ->where('location_id', $loc)->where(fn ($q) => $q->where('tag_number', $code)->orWhere('barcode', $code)->orWhere('huid', $code))->first();
        if ($tag) {
            if ($tag->status !== 'in_stock') {
                abort(422, "Tag {$tag->tag_number} is {$tag->status}.");
            }

            return $this->ok(['type' => 'tag', 'tag' => $this->presentTag($tag), 'product' => $this->present($tag->product, false)]);
        }
        $p = Product::with('purity:id,label,fineness', 'metal:id,code,name', 'category:id,name')
            ->where('status', 'active')->where(fn ($q) => $q->where('barcode', $code)->orWhere('sku', $code))->first();
        if (! $p) {
            abort(404, 'No item found for '.$code);
        }
        $pool = StockPool::where('location_id', $loc)->where('product_id', $p->id)->first();

        return $this->ok(['type' => $p->stock_type === 'tagged' ? 'tagged_product' : 'bulk', 'product' => $this->present($p, false),
            'pool' => $pool?->only(['quantity', 'gross_weight', 'net_weight', 'fine_weight'])]);
    }

    public function presentTag(ProductTag $t): array
    {
        $a = $t->only(['id', 'product_id', 'location_id', 'tag_number', 'barcode', 'huid', 'hallmark_details', 'gross_weight', 'stone_weight', 'other_weight',
            'net_weight', 'fine_weight', 'va_type', 'va_value', 'making_type', 'making_value', 'stone_charge', 'status', 'received_at']);
        if ($this->can('products.view_cost')) {
            $a['cost_amount'] = $t->cost_amount;
        }
        if ($t->relationLoaded('product')) {
            $a['product_name'] = $t->product?->name;
        }

        return $a;
    }

    public function tags(Request $r): JsonResponse
    {
        $this->authorizePerm('inventory.view', 'sales.create', 'products.view');
        $q = ProductTag::with('product:id,name,sku,metal_id,purity_id')
            ->when($r->query('location_id'), fn ($q, $v) => $q->where('location_id', (int) $v), fn ($q) => $q->atCurrentLocation())
            ->when($r->query('product_id'), fn ($q, $v) => $q->where('product_id', $v))
            ->when($r->query('status', 'in_stock'), fn ($q, $v) => $v === 'all' ? $q : $q->where('status', $v))
            ->when($r->query('q'), fn ($q, $s) => $q->where(fn ($q) => $q->where('tag_number', 'ilike', "%{$s}%")->orWhere('huid', $s)));

        return $this->page($q, $r, fn ($t) => $this->presentTag($t), ['id', 'tag_number', 'net_weight', 'received_at'], '-id');
    }

    public function updateTag(Request $r, ProductTag $tag): JsonResponse
    {
        $this->authorizePerm('products.update');
        $d = $r->validate([
            'huid' => ['nullable', 'string', 'size:6', 'alpha_num', Rule::unique('product_tags')->where('tenant_id', $this->ctx()->tenantId())->ignore($tag->id)],
            'hallmark_details' => ['nullable', 'string', 'max:120'],
            'va_type' => ['nullable', Rule::in(['none', 'percent', 'grams', 'fixed'])],
            'va_value' => ['nullable', 'numeric', 'min:0'],
            'making_type' => ['nullable', Rule::in(['none', 'fixed', 'per_gram', 'percent_metal', 'percent_metal_va'])],
            'making_value' => ['nullable', 'numeric', 'min:0'],
            'stone_charge' => ['nullable', 'numeric', 'min:0'],
        ]);
        $old = $tag->only(array_keys($d));
        $tag->forceFill(array_map(fn ($v) => $v, $d) + ['stone_charge' => $d['stone_charge'] ?? $tag->stone_charge])->save();
        $this->audit->log('product_tag.updated', $tag, $old, $tag->only(array_keys($d)));

        return $this->ok($this->presentTag($tag));
    }

    // ---------------------------------------------------------------- import / export

    public function export(Request $r): StreamedResponse
    {
        $this->authorizePerm('products.import');
        $this->audit->log('products.exported', 'Product');
        $rows = Product::with(['metal:id,code', 'purity:id,label', 'category:id,name', 'subcategory:id,name'])->orderBy('name');

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['sku', 'name', 'metal', 'category', 'subcategory', 'purity', 'stock_type', 'barcode', 'hsn_code', 'va_type', 'va_value', 'making_type', 'making_value', 'stone_charge', 'status']);
            $rows->chunk(500, function ($chunk) use ($out) {
                foreach ($chunk as $p) {
                    fputcsv($out, array_map(fn ($v) => is_string($v) && preg_match('/^[=+\-@]/', $v) ? "'".$v : $v, [
                        $p->sku, $p->name, $p->metal?->code, $p->category?->name, $p->subcategory?->name, $p->purity?->label, $p->stock_type, $p->barcode,
                        $p->hsn_code, $p->va_type, $p->va_value, $p->making_type, $p->making_value, $p->stone_charge, $p->status,
                    ]));
                }
            });
            fclose($out);
        }, 'products-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv']);
    }

    /** CSV import with row-level validation; all-or-nothing. */
    public function import(Request $r): JsonResponse
    {
        $this->authorizePerm('products.import');
        $r->validate(['file' => ['required', 'file', 'mimes:csv,txt', 'max:5120'], 'dry_run' => ['boolean']]);
        $fh = fopen($r->file('file')->getRealPath(), 'r');
        $header = array_map(fn ($h) => strtolower(trim((string) $h)), fgetcsv($fh) ?: []);
        $required = ['name', 'metal', 'category', 'purity', 'stock_type'];
        if ($missing = array_diff($required, $header)) {
            abort(422, 'Missing columns: '.implode(', ', $missing));
        }
        $metals = \App\Models\Metal::pluck('id', 'code')->mapWithKeys(fn ($v, $k) => [strtolower($k) => $v]);
        $errors = [];
        $valid = [];
        $line = 1;
        while (($row = fgetcsv($fh)) !== false && $line < 5001) {
            $line++;
            $d = array_combine($header, array_pad($row, count($header), null));
            $metalId = $metals[strtolower(trim((string) $d['metal']))] ?? null;
            $cat = $metalId ? Category::where('metal_id', $metalId)->whereNull('parent_id')->whereRaw('lower(name) = ?', [strtolower(trim($d['category']))])->first() : null;
            $sub = ($cat && ! empty($d['subcategory'])) ? Category::where('parent_id', $cat->id)->whereRaw('lower(name) = ?', [strtolower(trim($d['subcategory']))])->first() : null;
            $pur = $metalId ? Purity::where('metal_id', $metalId)->where('label', trim((string) $d['purity']))->first() : null;
            $rowErr = [];
            if (! $metalId) { $rowErr[] = 'unknown metal'; }
            if (! $cat) { $rowErr[] = 'unknown category'; }
            if (! $pur) { $rowErr[] = 'unknown purity'; }
            if (! in_array($d['stock_type'], ['tagged', 'bulk'], true)) { $rowErr[] = 'stock_type must be tagged or bulk'; }
            if (! empty($d['sku']) && Product::withTrashed()->where('sku', $d['sku'])->exists()) { $rowErr[] = 'duplicate sku'; }
            if (trim((string) $d['name']) === '') { $rowErr[] = 'name required'; }
            if ($rowErr) {
                $errors[] = ['line' => $line, 'errors' => $rowErr];
                continue;
            }
            $valid[] = [
                'name' => substr(trim($d['name']), 0, 160), 'sku' => $d['sku'] ?: null, 'metal_id' => $metalId, 'category_id' => $cat->id,
                'subcategory_id' => $sub?->id, 'purity_id' => $pur->id, 'stock_type' => $d['stock_type'], 'barcode' => $d['barcode'] ?? null ?: null,
                'hsn_code' => $d['hsn_code'] ?? null ?: $cat->default_hsn, 'va_type' => in_array($d['va_type'] ?? '', ['none', 'percent', 'grams', 'fixed'], true) ? $d['va_type'] : 'percent',
                'va_value' => is_numeric($d['va_value'] ?? null) ? $d['va_value'] : '0',
                'making_type' => in_array($d['making_type'] ?? '', ['none', 'fixed', 'per_gram', 'percent_metal', 'percent_metal_va'], true) ? $d['making_type'] : 'per_gram',
                'making_value' => is_numeric($d['making_value'] ?? null) ? $d['making_value'] : '0',
                'stone_charge' => is_numeric($d['stone_charge'] ?? null) ? $d['stone_charge'] : '0', 'status' => 'active',
            ];
        }
        fclose($fh);
        if ($errors || $r->boolean('dry_run')) {
            return response()->json(['message' => $errors ? 'Fix the errors and upload again. Nothing was imported.' : 'File is valid.', 'valid_rows' => count($valid), 'errors' => $errors], $errors ? 422 : 200);
        }
        DB::transaction(function () use ($valid) {
            foreach ($valid as $v) {
                $v['sku'] = $v['sku'] ?? $this->nextSku($v['metal_id'], $v['category_id']);
                Product::create($v);
            }
        });
        $this->audit->log('products.imported', 'Product', null, ['count' => count($valid)]);

        return response()->json(['message' => count($valid).' products imported.', 'valid_rows' => count($valid), 'errors' => []]);
    }
}
