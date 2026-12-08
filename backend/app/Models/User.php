<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * Users are not under the tenant global scope because authentication must look them up before
 * a tenant context exists. Every tenant-facing query uses scopeOfCurrentTenant() explicitly.
 */
class User extends Authenticatable
{
    use Notifiable, SoftDeletes;

    protected $fillable = ['name', 'email', 'phone', 'password'];

    protected $hidden = ['password', 'remember_token', 'mfa_secret'];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'is_super_admin' => 'boolean',
            'mfa_enabled' => 'boolean',
            'mfa_secret' => 'encrypted',
            'locked_until' => 'datetime',
            'last_login_at' => 'datetime',
            'password_changed_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function locations(): BelongsToMany
    {
        return $this->belongsToMany(BusinessLocation::class, 'user_location_assignments', 'user_id', 'location_id')
            ->withTimestamps();
    }

    public function roleAssignments(): HasMany
    {
        return $this->hasMany(UserRoleAssignment::class);
    }

    public function scopeOfCurrentTenant($q)
    {
        return $q->where('tenant_id', app(\App\Support\Tenancy\TenantContext::class)->requireTenant());
    }

    public function isActive(): bool
    {
        return $this->status === 'active' && ($this->locked_until === null || $this->locked_until->isPast());
    }

    /** Invalidate cached permissions everywhere. */
    public function bumpPermissionsVersion(): void
    {
        $this->newQuery()->whereKey($this->id)->increment('permissions_version');
        $this->refresh();
    }
}
