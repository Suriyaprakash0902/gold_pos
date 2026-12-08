<?php

namespace App\Services\Access;

use App\Models\Permission;
use App\Models\User;
use App\Models\UserLocationAssignment;
use App\Models\UserRoleAssignment;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class AccessService
{
    /** Per-request memo to avoid repeated cache hits. */
    private array $memo = [];

    public function __construct(private TenantContext $ctx) {}

    /** Expand catalogue into flat rows [key, module, action, label]. */
    public static function catalogue(): array
    {
        $rows = [];
        $sensitive = config('permissions.sensitive', []);
        $sort = 0;
        foreach (config('permissions.modules') as $module => $def) {
            foreach ($def['actions'] as $action => $label) {
                $key = "{$module}.{$action}";
                $rows[] = ['key' => $key, 'module' => $module, 'action' => $action, 'label' => $label,
                    'is_sensitive' => in_array($key, $sensitive, true), 'sort' => $sort++];
            }
        }

        return $rows;
    }

    /** Resolve wildcard patterns ("sales.*", "*") to concrete keys. */
    public static function expand(array|string $patterns): array
    {
        $all = array_column(self::catalogue(), 'key');
        if ($patterns === '*') {
            return $all;
        }
        $out = [];
        foreach ($patterns as $p) {
            if (str_ends_with($p, '.*')) {
                $prefix = substr($p, 0, -1);
                $out = array_merge($out, array_filter($all, fn ($k) => str_starts_with($k, $prefix)));
            } elseif (in_array($p, $all, true)) {
                $out[] = $p;
            }
        }

        return array_values(array_unique($out));
    }

    /** Location ids the user is assigned to (active locations only). */
    public function locationIds(User $user): array
    {
        if ($user->is_super_admin) {
            return [];
        }
        $key = "u{$user->id}:v{$user->permissions_version}:locations";

        return $this->memo[$key] ??= Cache::remember("t{$user->tenant_id}:access:{$key}", 600, fn () => DB::table('user_location_assignments as a')
            ->join('business_locations as l', 'l.id', '=', 'a.location_id')
            ->where('a.user_id', $user->id)->where('a.tenant_id', $user->tenant_id)
            ->where('l.is_active', true)->whereNull('l.deleted_at')
            ->orderBy('l.name')->pluck('l.id')->map(fn ($v) => (int) $v)->all());
    }

    /** Effective permission keys for a user at a location. */
    public function permissions(User $user, ?int $locationId): array
    {
        if ($user->is_super_admin) {
            // Audited support session: may VIEW everything; writes are blocked by middleware and a
            // read-only database transaction mode.
            return $this->ctx->supportSessionId() ? array_column(self::catalogue(), 'key') : [];
        }
        if ($user->tenant_id === null) {
            return [];
        }
        $loc = $locationId ?? 0;
        $key = "u{$user->id}:v{$user->permissions_version}:l{$loc}:perms";

        return $this->memo[$key] ??= Cache::remember("t{$user->tenant_id}:access:{$key}", 600, function () use ($user, $locationId) {
            return DB::table('user_role_assignments as ura')
                ->join('role_permissions as rp', 'rp.role_id', '=', 'ura.role_id')
                ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
                ->where('ura.user_id', $user->id)
                ->where('ura.tenant_id', $user->tenant_id)
                ->where(function ($q) use ($locationId) {
                    $q->whereNull('ura.location_id');
                    if ($locationId) {
                        $q->orWhere('ura.location_id', $locationId);
                    }
                })
                ->distinct()->orderBy('p.key')->pluck('p.key')->all();
        });
    }

    public function has(User $user, string $permission, ?int $locationId = null): bool
    {
        return in_array($permission, $this->permissions($user, $locationId ?? $this->ctx->locationId()), true);
    }

    public function authorize(User $user, string $permission): void
    {
        if (! $this->has($user, $permission)) {
            throw new AuthorizationException("You do not have permission: {$permission}");
        }
    }

    /** Highest approval limits granted by roles active at this location. */
    public function limits(User $user, ?int $locationId = null): array
    {
        $locationId ??= $this->ctx->locationId();
        $row = DB::table('user_role_assignments as ura')
            ->join('roles as r', 'r.id', '=', 'ura.role_id')
            ->where('ura.user_id', $user->id)->where('ura.tenant_id', $user->tenant_id)
            ->where(fn ($q) => $q->whereNull('ura.location_id')->orWhere('ura.location_id', $locationId))
            ->selectRaw('COALESCE(MAX(r.max_discount_percent),0) AS d, COALESCE(MAX(r.max_rate_override_percent),0) AS r')
            ->first();

        return ['max_discount_percent' => (string) ($row->d ?? '0'), 'max_rate_override_percent' => (string) ($row->r ?? '0')];
    }

    /**
     * Anti privilege-escalation: the actor may only grant permissions they hold (at *every* location
     * they are delegating to) and only assign locations they themselves are assigned to.
     */
    public function assertCanDelegate(User $actor, array $permissionKeys, array $locationIds, ?User $target = null): void
    {
        if ($target && $target->id === $actor->id) {
            throw new AuthorizationException('You cannot change your own roles, permissions or locations.');
        }
        $myLocations = $this->locationIds($actor);
        $foreign = array_diff(array_map('intval', $locationIds), $myLocations);
        if ($foreign) {
            throw new AuthorizationException('You can only assign locations you are assigned to.');
        }
        $checkLocations = $locationIds ?: [null];
        foreach ($checkLocations as $loc) {
            $mine = $this->permissions($actor, $loc ? (int) $loc : null);
            // Tenant-wide (null) roles: actor must hold the permission tenant-wide.
            if ($loc === null) {
                $mine = $this->tenantWidePermissions($actor);
            }
            $missing = array_diff($permissionKeys, $mine);
            if ($missing) {
                throw new AuthorizationException('You cannot grant permissions you do not have: '.implode(', ', array_slice($missing, 0, 5)));
            }
        }
    }

    public function tenantWidePermissions(User $user): array
    {
        return DB::table('user_role_assignments as ura')
            ->join('role_permissions as rp', 'rp.role_id', '=', 'ura.role_id')
            ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('ura.user_id', $user->id)->whereNull('ura.location_id')
            ->distinct()->pluck('p.key')->all();
    }

    /** Permission ids for keys (validated against catalogue). */
    public function permissionIds(array $keys): array
    {
        return Permission::whereIn('key', $keys)->pluck('id')->all();
    }

    /** Assign roles + locations to a user in one step (caller already authorised). */
    public function syncUserAccess(User $user, array $locationIds, array $roleAssignments, User $actor): void
    {
        DB::transaction(function () use ($user, $locationIds, $roleAssignments, $actor) {
            UserLocationAssignment::where('user_id', $user->id)->whereNotIn('location_id', $locationIds ?: [0])->delete();
            foreach ($locationIds as $lid) {
                UserLocationAssignment::firstOrCreate(['user_id' => $user->id, 'location_id' => $lid], ['assigned_by' => $actor->id]);
            }
            UserRoleAssignment::where('user_id', $user->id)->delete();
            foreach ($roleAssignments as $ra) {
                UserRoleAssignment::create([
                    'user_id' => $user->id, 'role_id' => $ra['role_id'],
                    'location_id' => $ra['location_id'] ?? null, 'assigned_by' => $actor->id,
                ]);
            }
            if (! in_array($user->default_location_id, $locationIds, false)) {
                $user->forceFill(['default_location_id' => $locationIds[0] ?? null])->save();
            }
            $user->bumpPermissionsVersion();
        });
    }

    /** Bump version for every user holding a role (after the role's permissions change). */
    public function invalidateRole(int $roleId): void
    {
        $ids = UserRoleAssignment::where('role_id', $roleId)->pluck('user_id')->unique();
        User::whereIn('id', $ids)->increment('permissions_version');
    }
}
