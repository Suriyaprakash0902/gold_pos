<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Models\Category;
use App\Models\Metal;
use App\Models\Purity;
use App\Models\TaxRate;
use App\Services\Audit\AuditService;
use App\Support\Decimal\Dec;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class MasterDataController extends ApiController
{
    public function __construct(private AuditService $audit) {}

    private function bust(): void
    {
        Cache::forget($this->ctx()->cacheKey('masters'));
        app(\App\Services\Rates\RateService::class)->bumpVersion();
    }

    /** Metals with purities & category tree – cached per tenant (used by every billing screen). */
    public function masters(): JsonResponse
    {
        $data = Cache::remember($this->ctx()->cacheKey('masters'), 600, fn () => [
            'metals' => Metal::orderBy('sort')->get(['id', 'code', 'name', 'is_active']),
            'purities' => Purity::orderBy('metal_id')->orderBy('sort')->get(['id', 'metal_id', 'label', 'karat', 'fineness', 'conversion_factor', 'is_reference', 'is_active', 'sort']),
            'categories' => Category::orderBy('sort')->orderBy('name')->get(['id', 'metal_id', 'parent_id', 'name', 'code', 'default_hsn', 'is_active']),
            'tax_rates' => TaxRate::orderBy('hsn_code')->get(['id', 'name', 'hsn_code', 'rate', 'applies_to', 'is_default', 'is_active']),
        ]);

        return $this->ok($data);
    }

    // ---------------------------------------------------------------- metals & purities

    public function storeMetal(Request $r): JsonResponse
    {
        $this->authorizePerm('purities.manage');
        $d = $r->validate([
            'code' => ['required', 'alpha_dash', 'max:20', Rule::unique('metals')->where('tenant_id', $this->ctx()->tenantId())],
            'name' => ['required', 'string', 'max:60'],
        ]);
        $m = Metal::create($d + ['is_active' => true]);
        $this->audit->log('metal.created', $m, null, $d);
        $this->bust();

        return $this->ok($m, 201);
    }

    public function storePurity(Request $r): JsonResponse
    {
        $this->authorizePerm('purities.manage');
        $d = $this->validatePurity($r);
        $p = DB::transaction(function () use ($d) {
            if (! empty($d['is_reference'])) {
                Purity::where('metal_id', $d['metal_id'])->update(['is_reference' => false]);
            }

            return Purity::create($d + ['conversion_factor' => Dec::round(Dec::div($d['fineness'], '1000'), 8)]);
        });
        $this->audit->log('purity.created', $p, null, $d);
        $this->bust();

        return $this->ok($p, 201);
    }

    public function updatePurity(Request $r, Purity $purity): JsonResponse
    {
        $this->authorizePerm('purities.manage');
        $d = $this->validatePurity($r, $purity);
        $old = $purity->toArray();
        DB::transaction(function () use ($d, $purity) {
            if (! empty($d['is_reference'])) {
                Purity::where('metal_id', $purity->metal_id)->where('id', '<>', $purity->id)->update(['is_reference' => false]);
            }
            unset($d['metal_id']); // metal of a purity is immutable
            $purity->fill($d + ['conversion_factor' => Dec::round(Dec::div($d['fineness'], '1000'), 8)])->save();
        });
        $this->audit->log('purity.updated', $purity, $old, $purity->toArray());
        $this->bust();

        return $this->ok($purity);
    }

    private function validatePurity(Request $r, ?Purity $p = null): array
    {
        $tid = $this->ctx()->tenantId();

        return $r->validate([
            'metal_id' => [$p ? 'sometimes' : 'required', Rule::exists('metals', 'id')->where('tenant_id', $tid)],
            'label' => ['required', 'string', 'max:20', Rule::unique('purities')->where('tenant_id', $tid)->where('metal_id', $p?->metal_id ?? $r->input('metal_id'))->ignore($p?->id)],
            'karat' => ['nullable', 'numeric', 'between:0,24'],
            'fineness' => ['required', 'numeric', 'gt:0', 'max:1000'],
            'is_reference' => ['boolean'],
            'is_active' => ['boolean'],
            'sort' => ['integer', 'min:0'],
        ]);
    }

    // ---------------------------------------------------------------- categories

    public function storeCategory(Request $r): JsonResponse
    {
        $this->authorizePerm('categories.manage');
        $d = $this->validateCategory($r);
        $c = Category::create($d);
        $this->audit->log('category.created', $c, null, $d);
        $this->bust();

        return $this->ok($c, 201);
    }

    public function updateCategory(Request $r, Category $category): JsonResponse
    {
        $this->authorizePerm('categories.manage');
        $d = $this->validateCategory($r, $category);
        if (($d['parent_id'] ?? null) == $category->id) {
            abort(422, 'A category cannot be its own parent.');
        }
        $old = $category->toArray();
        unset($d['metal_id']);
        $category->fill($d)->save();
        $this->audit->log('category.updated', $category, $old, $category->toArray());
        $this->bust();

        return $this->ok($category);
    }

    public function destroyCategory(Category $category): JsonResponse
    {
        $this->authorizePerm('categories.manage');
        if (\App\Models\Product::where('category_id', $category->id)->orWhere('subcategory_id', $category->id)->exists() || $category->children()->exists()) {
            abort(422, 'Category is in use. Deactivate it instead.');
        }
        $category->delete();
        $this->audit->log('category.deleted', $category);
        $this->bust();

        return response()->json(['message' => 'Deleted.']);
    }

    private function validateCategory(Request $r, ?Category $c = null): array
    {
        $tid = $this->ctx()->tenantId();
        $metalId = $c?->metal_id ?? $r->input('metal_id');

        return $r->validate([
            'metal_id' => [$c ? 'sometimes' : 'required', Rule::exists('metals', 'id')->where('tenant_id', $tid)],
            'parent_id' => ['nullable', Rule::exists('categories', 'id')->where('tenant_id', $tid)->where('metal_id', $metalId)->whereNull('parent_id')],
            'name' => ['required', 'string', 'max:80'],
            'code' => ['nullable', 'string', 'max:20'],
            'default_hsn' => ['nullable', 'string', 'max:10'],
            'is_active' => ['boolean'],
            'sort' => ['integer', 'min:0'],
        ]);
    }

    // ---------------------------------------------------------------- tax rates

    public function storeTaxRate(Request $r): JsonResponse
    {
        $this->authorizePerm('settings.manage');
        $d = $this->validateTax($r);
        $t = DB::transaction(function () use ($d) {
            if (! empty($d['is_default'])) {
                TaxRate::query()->update(['is_default' => false]);
            }

            return TaxRate::create($d);
        });
        $this->audit->log('tax_rate.created', $t, null, $d);
        $this->bust();

        return $this->ok($t, 201);
    }

    public function updateTaxRate(Request $r, TaxRate $taxRate): JsonResponse
    {
        $this->authorizePerm('settings.manage');
        $d = $this->validateTax($r, $taxRate);
        $old = $taxRate->toArray();
        DB::transaction(function () use ($d, $taxRate) {
            if (! empty($d['is_default'])) {
                TaxRate::where('id', '<>', $taxRate->id)->update(['is_default' => false]);
            }
            $taxRate->fill($d)->save();
        });
        $this->audit->log('tax_rate.updated', $taxRate, $old, $taxRate->toArray());
        $this->bust();

        return $this->ok($taxRate);
    }

    private function validateTax(Request $r, ?TaxRate $t = null): array
    {
        return $r->validate([
            'name' => ['required', 'string', 'max:80'],
            'hsn_code' => ['required', 'string', 'max:10', Rule::unique('tax_rates')->where('tenant_id', $this->ctx()->tenantId())->where('applies_to', $r->input('applies_to', 'goods'))->ignore($t?->id)],
            'rate' => ['required', 'numeric', 'between:0,100'],
            'applies_to' => ['required', Rule::in(['goods', 'service', 'job_work'])],
            'is_default' => ['boolean'],
            'is_active' => ['boolean'],
        ]);
    }
}
