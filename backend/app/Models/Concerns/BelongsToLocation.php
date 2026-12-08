<?php

namespace App\Models\Concerns;

use App\Models\BusinessLocation;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Location-owned records: visible only within the user's assigned locations.
 * Use ->atCurrentLocation() for screens bound to the active location.
 */
trait BelongsToLocation
{
    use BelongsToTenant;

    public static function bootBelongsToLocation(): void
    {
        static::addGlobalScope('location', function (Builder $q) {
            $ctx = app(TenantContext::class);
            if ($ctx->hasTenant() && ! $ctx->isPlatform()) {
                $q->whereIn($q->getModel()->getTable().'.'.static::locationColumn(), $ctx->allowedLocationIds() ?: [0]);
            }
        });

        static::creating(function ($model) {
            $ctx = app(TenantContext::class);
            $col = static::locationColumn();
            if ($model->{$col} === null) {
                $model->{$col} = $ctx->requireLocation();
            }
            if ($ctx->hasTenant() && ! $ctx->isPlatform() && ! $ctx->canAccessLocation((int) $model->{$col})) {
                throw new AuthorizationException('You are not assigned to this location.');
            }
        });

        static::updating(function ($model) {
            if ($model->isDirty(static::locationColumn())) {
                throw new AuthorizationException('Location of a record cannot be changed.');
            }
        });
    }

    public static function locationColumn(): string
    {
        return 'location_id';
    }

    public function scopeAtCurrentLocation(Builder $q): Builder
    {
        return $q->where($this->getTable().'.'.static::locationColumn(), app(TenantContext::class)->requireLocation());
    }

    /** Filter by a requested location, or all assigned locations when null. Never widens scope. */
    public function scopeForLocations(Builder $q, ?array $locationIds): Builder
    {
        $allowed = app(TenantContext::class)->allowedLocationIds();
        $ids = $locationIds ? array_values(array_intersect(array_map('intval', $locationIds), $allowed)) : $allowed;

        return $q->whereIn($this->getTable().'.'.static::locationColumn(), $ids ?: [0]);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(BusinessLocation::class, static::locationColumn());
    }
}
