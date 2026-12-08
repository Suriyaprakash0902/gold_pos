<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MetalRate extends Model
{
    use BelongsToTenant;

    protected $table = 'metal_rates';

    protected $guarded = ['id', 'tenant_id'];

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'effective_from' => 'datetime',
        ];
    }

    public function metal(): BelongsTo
    {
        return $this->belongsTo(Metal::class, 'metal_id');
    }

    public function purity(): BelongsTo
    {
        return $this->belongsTo(Purity::class, 'purity_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(BusinessLocation::class, 'location_id');
    }
}
