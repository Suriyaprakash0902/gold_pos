<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Purity extends Model
{
    use BelongsToTenant;

    protected $table = 'purities';

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return [
            'is_reference' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function metal(): BelongsTo
    {
        return $this->belongsTo(Metal::class, 'metal_id');
    }
}
