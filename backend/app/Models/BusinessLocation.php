<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class BusinessLocation extends Model
{
    use BelongsToTenant, SoftDeletes;

    protected $table = 'business_locations';

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return ['settings' => 'array', 'is_active' => 'boolean'];
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_location_assignments', 'location_id', 'user_id');
    }

    /** Only locations assigned to the current user. */
    public function scopeAssigned(Builder $q): Builder
    {
        $ctx = app(TenantContext::class);

        return $ctx->isPlatform() ? $q : $q->whereIn('business_locations.id', $ctx->allowedLocationIds() ?: [0]);
    }
}
