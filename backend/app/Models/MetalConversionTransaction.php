<?php

namespace App\Models;

use App\Models\Concerns\BelongsToLocation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MetalConversionTransaction extends Model
{
    use BelongsToLocation;

    protected $table = 'metal_conversion_transactions';

    protected $guarded = ['id', 'tenant_id'];

    public const UPDATED_AT = null;

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
