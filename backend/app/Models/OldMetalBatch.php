<?php

namespace App\Models;

use App\Models\Concerns\BelongsToLocation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OldMetalBatch extends Model
{
    use BelongsToLocation;

    protected $table = 'old_metal_batches';

    protected $guarded = ['id', 'tenant_id'];

    public function metal(): BelongsTo
    {
        return $this->belongsTo(Metal::class, 'metal_id');
    }

    public function purity(): BelongsTo
    {
        return $this->belongsTo(Purity::class, 'purity_id');
    }

    public function conversions(): HasMany
    {
        return $this->hasMany(MetalConversionTransaction::class, 'old_metal_batch_id');
    }
}
