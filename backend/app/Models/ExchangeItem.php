<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExchangeItem extends Model
{
    use BelongsToTenant;

    protected $table = 'exchange_items';

    protected $guarded = ['id', 'tenant_id'];

    public $timestamps = false;

    public function metal(): BelongsTo
    {
        return $this->belongsTo(Metal::class, 'metal_id');
    }

    public function purity(): BelongsTo
    {
        return $this->belongsTo(Purity::class, 'purity_id');
    }
}
