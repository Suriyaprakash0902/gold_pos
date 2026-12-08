<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SaleItem extends Model
{
    use BelongsToTenant;

    protected $table = 'sale_items';

    protected $guarded = ['id', 'tenant_id'];

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'rate_overridden' => 'boolean',
        ];
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class, 'sale_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function tag(): BelongsTo
    {
        return $this->belongsTo(ProductTag::class, 'product_tag_id');
    }

    public function pool(): BelongsTo
    {
        return $this->belongsTo(StockPool::class, 'stock_pool_id');
    }

    public function metal(): BelongsTo
    {
        return $this->belongsTo(Metal::class, 'metal_id');
    }
}
