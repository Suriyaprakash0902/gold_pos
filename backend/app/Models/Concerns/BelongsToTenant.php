<?php

namespace App\Models\Concerns;

use App\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

/**
 * Application-layer tenant isolation (RLS is the database-layer backstop).
 * - Every query is scoped to the current tenant.
 * - tenant_id is filled from context on create and can never be changed.
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope('tenant', function (Builder $q) {
            $ctx = app(TenantContext::class);
            if ($ctx->hasTenant()) {
                $q->where($q->getModel()->getTable().'.tenant_id', $ctx->tenantId());
            } elseif (! $ctx->isPlatform()) {
                // No context and not platform: return nothing rather than everything.
                $q->whereRaw('1 = 0');
            }
        });

        static::creating(function ($model) {
            $ctx = app(TenantContext::class);
            if ($ctx->hasTenant()) {
                if ($model->tenant_id !== null && (int) $model->tenant_id !== $ctx->tenantId()) {
                    throw new RuntimeException('Cross-tenant write blocked.');
                }
                $model->tenant_id = $ctx->tenantId();
            } elseif ($model->tenant_id === null) {
                throw new RuntimeException('Cannot create '.class_basename($model).' without tenant context.');
            }
        });

        static::updating(function ($model) {
            if ($model->isDirty('tenant_id')) {
                throw new RuntimeException('tenant_id is immutable.');
            }
        });
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
