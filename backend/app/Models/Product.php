<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Product extends Model
{
    use BelongsToTenant, SoftDeletes;

    protected $table = 'products';

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return [
            'hallmark_required' => 'boolean',
        ];
    }

    public function metal(): BelongsTo
    {
        return $this->belongsTo(Metal::class, 'metal_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'category_id');
    }

    public function subcategory(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'subcategory_id');
    }

    public function purity(): BelongsTo
    {
        return $this->belongsTo(Purity::class, 'purity_id');
    }

    public function taxRate(): BelongsTo
    {
        return $this->belongsTo(TaxRate::class, 'tax_rate_id');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_id');
    }

    public function tags(): HasMany
    {
        return $this->hasMany(ProductTag::class, 'product_id');
    }

    public function pools(): HasMany
    {
        return $this->hasMany(StockPool::class, 'product_id');
    }

    public function balances(): HasMany
    {
        return $this->hasMany(InventoryBalance::class, 'product_id');
    }
}
