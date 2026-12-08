<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockCountItem extends Model
{
    use BelongsToTenant;

    protected $table = 'stock_count_items';

    protected $guarded = ['id', 'tenant_id'];

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'scanned_tags' => 'array',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }
}
