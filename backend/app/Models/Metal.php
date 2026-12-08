<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Metal extends Model
{
    use BelongsToTenant;

    protected $table = 'metals';

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function purities(): HasMany
    {
        return $this->hasMany(Purity::class, 'metal_id');
    }

    public function categories(): HasMany
    {
        return $this->hasMany(Category::class, 'metal_id');
    }
}
