<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Models\AppNotification;
use App\Models\AuditLog;
use App\Models\BusinessLocation;
use App\Models\CashRegister;
use App\Models\Permission;
use App\Models\PermissionChangeLog;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserRoleAssignment;
use App\Services\Audit\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class AdminController extends ApiController
{
    public function __construct(private AuditService $audit) {}

    private function planLimit(string $key): ?int
    {
        $sub = Subscription::with('plan')->orderByDesc('ends_on')->first();
        if (! $sub) {
            return null;
        }

        return $key === 'users' ? ($sub->max_users_override ?? $sub->plan?->max_users) : ($sub->max_locations_override ?? $sub->plan?->max_locations);
    }

    // ================================================================ users

    public function users(Request $r): JsonResponse
    {
        $this->authorizePerm('users.manage');
        $allowed = $this->ctx()->allowedLocationIds() ?: [0];
        $q = User::ofCurrentTenant()->with(['locations:id,name', 'roleAssignments.role:id,name', 'roleAssignments.location:id,name'])
            // Only users who share at least one of my locations (or have none yet).
            ->where(fn ($q) => $q->whereHas('locations', fn ($l) => $l->whereIn('business_locations.id', $allowed))->orWhereDoesntHave('locations'))
            ->when($r->query('q'), fn ($q, $s) => $q->where(fn ($q) => $q->where('name', 'ilike', "%{$s}%")->orWhere('email', 'ilike', "%{$s}%")))
            ->when($r->query('status'), fn ($q, $v) => $q->where('status', $v));

        return $this->page($q, $r, fn (User $u) => $this->presentUser($u), ['id', 'name', 'created_at'], 'name');
    }

    private function presentUser(User $u): array
    {
        return $u->only(['id', 'name', 'email', 'phone', 'status', 'mfa_enabled', 'last_login_at', 'created_at', 'default_location_id']) + [
            'locations' => $u->locations->map(fn ($l) => ['id' => $l->id, 'name' => $l->name]),
            'roles' => $u->roleAssignments->map(fn ($a) => ['role_id' => $a->role_id, 'role' => $a->role?->name, 'location_id' => $a->location_id, 'location' => $a->location?->name]),
        ];
    }

    private function accessRules(): array
    {
        $tid = $this->ctx()->tenantId();

        return [
            'location_ids' => ['required', 'array', 'min:1'],
            'location_ids.*' => ['integer', Rule::exists('business_locations', 'id')->where('tenant_id', $tid)],
            'roles' => ['required', 'array', 'min:1'],
            'roles.*.role_id' => ['required', 'integer', Rule::exists('roles', 'id')->where('tenant_id', $tid)],
            'roles.*.location_id' => ['nullable', 'integer'],
        ];
    }

    /** Delegation check: actor must hold every permission in the roles being assigned, at the target locations. */
    private function assertDelegation(User $actor, array $d, ?User $target = null): void
    {
        foreach ($d['roles'] as $ra) {
            if (! empty($ra['location_id']) && ! in_array((int) $ra['location_id'], array_map('intval', $d['location_ids']), true)) {
                abort(422, 'A location-specific role must use one of the selected locations.');
            }
            $keys = DB::table('role_permissions as rp')->join('permissions as p', 'p.id', '=', 'rp.permission_id')->where('rp.role_id', $ra['role_id'])->pluck('p.key')->all();
            $this->access()->assertCanDelegate($actor, $keys, ! empty($ra['location_id']) ? [(int) $ra['location_id']] : array_map('intval', $d['location_ids']), $target);
        }
        $this->access()->assertCanDelegate($actor, [], array_map('intval', $d['location_ids']), $target);
    }

    public function storeUser(Request $r): JsonResponse
    {
        $this->authorizePerm('users.manage');
        $d = $r->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:160', Rule::unique('users', 'email')],
            'phone' => ['nullable', 'regex:/^[6-9]\d{9}$/'],
            'password' => ['required', Password::min(10)->mixedCase()->numbers()],
        ] + $this->accessRules());
        $limit = $this->planLimit('users');
        if ($limit !== null && User::ofCurrentTenant()->where('status', '<>', 'inactive')->count() >= $limit) {
            abort(422, "Your plan allows {$limit} users. Upgrade the subscription to add more.");
        }
        $this->assertDelegation($r->user(), $d);

        $u = DB::transaction(function () use ($d, $r) {
            $u = new User();
            $u->forceFill(['tenant_id' => $this->ctx()->tenantId(), 'name' => $d['name'], 'email' => strtolower($d['email']), 'phone' => $d['phone'] ?? null,
                'password' => $d['password'], 'status' => 'active', 'password_changed_at' => now()])->save();
            $this->access()->syncUserAccess($u, array_map('intval', $d['location_ids']), $d['roles'], $r->user());

            return $u;
        });
        $this->audit->log('user.created', $u, null, ['email' => $u->email, 'locations' => $d['location_ids'], 'roles' => $d['roles']]);

        return $this->ok($this->presentUser($u->load(['locations', 'roleAssignments.role', 'roleAssignments.location'])), 201);
    }

    private function findUser(int $id): User
    {
        return User::ofCurrentTenant()->findOrFail($id);
    }

    public function updateUser(Request $r, int $id): JsonResponse
    {
        $this->authorizePerm('users.manage');
        $u = $this->findUser($id);
        $d = $r->validate([
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['nullable', 'regex:/^[6-9]\d{9}$/'],
            'status' => ['required', Rule::in(['active', 'suspended', 'inactive'])],
        ] + $this->accessRules());
        $this->assertDelegation($r->user(), $d, $u);
        // The target's current access must also be within the actor's authority (cannot strip a superior).
        $this->access()->assertCanDelegate($r->user(), $this->access()->tenantWidePermissions($u), [], $u);

        $old = $this->presentUser($u->load(['locations', 'roleAssignments.role']));
        DB::transaction(function () use ($u, $d, $r) {
            $u->forceFill(['name' => $d['name'], 'phone' => $d['phone'] ?? null, 'status' => $d['status']])->save();
            $this->access()->syncUserAccess($u, array_map('intval', $d['location_ids']), $d['roles'], $r->user());
            if ($d['status'] !== 'active') {
                DB::table('sessions')->where('user_id', $u->id)->delete(); // immediate revocation
            }
        });
        $new = $this->presentUser($u->fresh(['locations', 'roleAssignments.role', 'roleAssignments.location']));
        $this->audit->log('user.access_changed', $u, $old, $new);
        PermissionChangeLog::create(['actor_id' => $r->user()->id, 'subject_type' => 'user', 'subject_id' => $u->id,
            'added' => array_values(array_diff(array_column($new['roles']->all(), 'role'), array_column($old['roles']->all(), 'role'))),
            'removed' => array_values(array_diff(array_column($old['roles']->all(), 'role'), array_column($new['roles']->all(), 'role')))]);

        return $this->ok($new);
    }

    public function resetUserPassword(Request $r, int $id): JsonResponse
    {
        $this->authorizePerm('users.manage');
        $u = $this->findUser($id);
        $this->access()->assertCanDelegate($r->user(), $this->access()->tenantWidePermissions($u), [], $u);
        $d = $r->validate(['password' => ['required', Password::min(10)->mixedCase()->numbers()]]);
        $u->forceFill(['password' => $d['password'], 'failed_login_count' => 0, 'locked_until' => null, 'password_changed_at' => now()])->save();
        DB::table('sessions')->where('user_id', $u->id)->delete();
        $this->audit->log('user.password_reset', $u);

        return response()->json(['message' => 'Password reset. The user was signed out everywhere.']);
    }

    // ================================================================ roles

    public function permissionCatalogue(): JsonResponse
    {
        $mods = config('permissions.modules');

        return $this->ok(collect(Permission::orderBy('sort')->get())->groupBy('module')->map(fn ($perms, $module) => [
            'module' => $module, 'label' => $mods[$module]['label'] ?? $module,
            'permissions' => $perms->map(fn ($p) => $p->only(['key', 'action', 'label', 'is_sensitive']))->values(),
        ])->values());
    }

    public function roles(): JsonResponse
    {
        $this->authorizePerm('roles.manage', 'users.manage');
        $roles = Role::with('permissions:id,key')->withCount('assignments')->orderBy('name')->get();

        return $this->ok($roles->map(fn ($r) => $r->only(['id', 'name', 'description', 'is_system', 'max_discount_percent', 'max_rate_override_percent', 'assignments_count'])
            + ['permissions' => $r->permissions->pluck('key')->values()]));
    }

    public function saveRole(Request $r, ?int $id = null): JsonResponse
    {
        $this->authorizePerm('roles.manage');
        $role = $id ? Role::findOrFail($id) : null;
        $d = $r->validate([
            'name' => ['required', 'string', 'max:80', Rule::unique('roles')->where('tenant_id', $this->ctx()->tenantId())->ignore($role?->id)],
            'description' => ['nullable', 'string', 'max:255'],
            'max_discount_percent' => ['required', 'numeric', 'between:0,100'],
            'max_rate_override_percent' => ['required', 'numeric', 'between:0,100'],
            'permissions' => ['array'],
            'permissions.*' => ['string', Rule::exists('permissions', 'key')],
        ]);
        $keys = array_values(array_unique($d['permissions'] ?? []));
        $actor = $r->user();
        // Cannot grant what you do not hold, nor set approval limits above your own.
        $this->access()->assertCanDelegate($actor, $keys, []);
        $myLimits = $this->access()->limits($actor);
        if (bccomp((string) $d['max_discount_percent'], $myLimits['max_discount_percent'], 3) > 0 || bccomp((string) $d['max_rate_override_percent'], $myLimits['max_rate_override_percent'], 3) > 0) {
            abort(422, 'Approval limits cannot exceed your own limits.');
        }
        if ($role && UserRoleAssignment::where('role_id', $role->id)->where('user_id', $actor->id)->exists()) {
            abort(403, 'You cannot edit a role assigned to yourself.');
        }
        if ($role) {
            // Removing permissions from a role is also delegation – actor must hold the existing ones too.
            $this->access()->assertCanDelegate($actor, $role->permissions()->pluck('key')->all(), []);
        }

        $before = $role ? $role->permissions()->pluck('key')->all() : [];
        $role = DB::transaction(function () use ($role, $d, $keys) {
            $role ??= new Role();
            $role->fill(collect($d)->except('permissions')->all())->save();
            RolePermission::where('role_id', $role->id)->delete();
            foreach ($this->access()->permissionIds($keys) as $pid) {
                RolePermission::create(['role_id' => $role->id, 'permission_id' => $pid]);
            }
            $this->access()->invalidateRole($role->id);

            return $role;
        });
        PermissionChangeLog::create(['actor_id' => $actor->id, 'subject_type' => 'role', 'subject_id' => $role->id,
            'added' => array_values(array_diff($keys, $before)), 'removed' => array_values(array_diff($before, $keys))]);
        $this->audit->log($id ? 'role.updated' : 'role.created', $role, ['permissions' => $before], ['permissions' => $keys]);

        return $this->ok($role->load('permissions:id,key'), $id ? 200 : 201);
    }

    public function duplicateRole(Request $r, int $id): JsonResponse
    {
        $this->authorizePerm('roles.manage');
        $src = Role::with('permissions:id,key')->findOrFail($id);
        $r->merge(['name' => $src->name.' (copy)', 'description' => $src->description, 'max_discount_percent' => $src->max_discount_percent,
            'max_rate_override_percent' => $src->max_rate_override_percent, 'permissions' => $src->permissions->pluck('key')->all()]);

        return $this->saveRole($r);
    }

    public function deleteRole(Request $r, int $id): JsonResponse
    {
        $this->authorizePerm('roles.manage');
        $role = Role::findOrFail($id);
        if (UserRoleAssignment::where('role_id', $role->id)->exists()) {
            abort(422, 'Role is assigned to users. Reassign them first.');
        }
        $role->delete();
        $this->audit->log('role.deleted', $role);

        return response()->json(['message' => 'Role deleted.']);
    }

    public function roleHistory(int $id): JsonResponse
    {
        $this->authorizePerm('roles.manage');

        return $this->ok(PermissionChangeLog::with('actor:id,name')->where('subject_type', 'role')->where('subject_id', $id)->latest('id')->limit(100)->get());
    }

    // ================================================================ locations

    public function locations(): JsonResponse
    {
        return $this->ok(BusinessLocation::assigned()->orderBy('name')->get());
    }

    public function saveLocation(Request $r, ?int $id = null): JsonResponse
    {
        $this->authorizePerm('locations.manage');
        $loc = $id ? BusinessLocation::assigned()->findOrFail($id) : null;
        $tid = $this->ctx()->tenantId();
        $d = $r->validate([
            'name' => ['required', 'string', 'max:160'],
            'code' => ['required', 'alpha_dash', 'max:20', Rule::unique('business_locations')->where('tenant_id', $tid)->ignore($loc?->id)],
            'invoice_prefix' => ['required', 'alpha_num', 'max:8', Rule::unique('business_locations')->where('tenant_id', $tid)->ignore($loc?->id)],
            'address' => ['nullable', 'string', 'max:500'], 'city' => ['nullable', 'string', 'max:80'], 'state' => ['nullable', 'string', 'max:80'],
            'state_code' => ['nullable', 'digits:2'], 'pincode' => ['nullable', 'digits:6'], 'phone' => ['nullable', 'string', 'max:20'],
            'gstin' => ['nullable', 'regex:/^\d{2}[A-Z]{5}\d{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/'],
            'is_active' => ['boolean'],
            'settings' => ['nullable', 'array'],
        ]);
        if (! empty($d['gstin'])) {
            $d['state_code'] = $d['state_code'] ?? substr($d['gstin'], 0, 2);
        }
        if (! $loc) {
            $limit = $this->planLimit('locations');
            if ($limit !== null && BusinessLocation::count() >= $limit) {
                abort(422, "Your plan allows {$limit} locations. Contact support to upgrade.");
            }
        }
        $old = $loc?->toArray();
        $loc = DB::transaction(function () use ($loc, $d, $r) {
            $isNew = ! $loc;
            $loc ??= new BusinessLocation();
            $loc->fill($d + ['is_active' => $d['is_active'] ?? true])->save();
            if ($isNew) {
                // Creator gets access; a default register is created.
                \App\Models\UserLocationAssignment::create(['user_id' => $r->user()->id, 'location_id' => $loc->id, 'assigned_by' => $r->user()->id]);
                $r->user()->bumpPermissionsVersion();
                $this->ctx()->setLocation($this->ctx()->locationId(), array_merge($this->ctx()->allowedLocationIds(), [$loc->id]));
                $reg = new CashRegister();
                $reg->forceFill(['location_id' => $loc->id, 'name' => 'Counter 1', 'is_active' => true])->save();
            }

            return $loc;
        });
        $this->audit->log($id ? 'location.updated' : 'location.created', $loc, $old, $loc->toArray());

        return $this->ok($loc, $id ? 200 : 201);
    }

    // ================================================================ settings

    public function settings(): JsonResponse
    {
        $this->authorizePerm('settings.manage');
        $t = Tenant::findOrFail($this->ctx()->tenantId());

        return $this->ok($t->only(['name', 'legal_name', 'gstin', 'pan', 'address', 'state_code', 'phone', 'email', 'logo_path', 'timezone', 'currency']) + ['settings' => $t->effectiveSettings()]);
    }

    public function updateSettings(Request $r): JsonResponse
    {
        $this->authorizePerm('settings.manage');
        $d = $r->validate([
            'legal_name' => ['nullable', 'string', 'max:200'], 'address' => ['nullable', 'string', 'max:500'],
            'phone' => ['nullable', 'string', 'max:20'], 'email' => ['nullable', 'email'],
            'gstin' => ['nullable', 'regex:/^\d{2}[A-Z]{5}\d{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/'], 'pan' => ['nullable', 'regex:/^[A-Z]{5}\d{4}[A-Z]$/'],
            'settings.rounding_step' => ['nullable', Rule::in(['0', '0.10', '0.50', '1', '10'])],
            'settings.tax_inclusive' => ['boolean'],
            'settings.require_daily_rate' => ['boolean'],
            'settings.require_exchange_approval_above' => ['nullable', 'numeric', 'min:0'],
            'settings.invoice.template' => ['nullable', Rule::in(['a4', 'a5', 'thermal'])],
            'settings.invoice.language' => ['nullable', Rule::in(['en', 'ta', 'en_ta'])],
            'settings.invoice.footer' => ['nullable', 'string', 'max:500'],
            'settings.invoice.terms' => ['nullable', 'string', 'max:2000'],
            'settings.invoice.show_hallmark' => ['boolean'], 'settings.invoice.show_stone_weight' => ['boolean'],
            'settings.loyalty.enabled' => ['boolean'], 'settings.loyalty.points_per_1000' => ['nullable', 'integer', 'min:0', 'max:100'],
        ]);
        $t = Tenant::findOrFail($this->ctx()->tenantId());
        $old = $t->effectiveSettings();
        $t->forceFill(collect($d)->except('settings')->all() + ['settings' => array_replace_recursive($t->settings ?? [], $d['settings'] ?? [])])->save();
        $this->audit->log('settings.updated', $t, $old, $t->effectiveSettings());
        \Illuminate\Support\Facades\Cache::forget($this->ctx()->cacheKey('masters'));

        return $this->ok($t->effectiveSettings());
    }

    public function uploadLogo(Request $r): JsonResponse
    {
        $this->authorizePerm('settings.manage');
        $r->validate(['logo' => ['required', 'image', 'mimes:png,jpg,jpeg,webp', 'max:1024', 'dimensions:max_width=2000,max_height=2000']]);
        $tid = $this->ctx()->tenantId();
        $path = $r->file('logo')->storeAs("tenants/{$tid}/branding", 'logo.'.$r->file('logo')->extension(), 'public');
        Tenant::whereKey($tid)->update(['logo_path' => '/storage/'.$path]);

        return $this->ok(['logo_path' => '/storage/'.$path]);
    }

    // ================================================================ audit & notifications

    public function auditLogs(Request $r): JsonResponse
    {
        $this->authorizePerm('audit_logs.view');
        [$from, $to] = $this->dateRange($r);
        $allowed = $this->ctx()->allowedLocationIds() ?: [0];
        $q = AuditLog::with(['actor:id,name', 'location:id,name'])->where('tenant_id', $this->ctx()->tenantId())
            ->where(fn ($q) => $q->whereNull('location_id')->orWhereIn('location_id', $allowed))
            ->whereBetween('created_at', [$from, $to])
            ->when($r->query('action'), fn ($q, $v) => $q->where('action', 'like', $v.'%'))
            ->when($r->query('actor_id'), fn ($q, $v) => $q->where('actor_id', $v))
            ->when($r->query('entity_type'), fn ($q, $v) => $q->where('entity_type', $v));

        return $this->page($q, $r, null, ['id', 'created_at'], '-id');
    }

    public function notifications(Request $r): JsonResponse
    {
        $q = AppNotification::where('user_id', $r->user()->id)->when($r->query('unread') === '1', fn ($q) => $q->whereNull('read_at'));

        return $this->page($q, $r, null, ['id'], '-id');
    }

    public function readNotifications(Request $r): JsonResponse
    {
        $ids = $r->validate(['ids' => ['nullable', 'array'], 'ids.*' => ['integer']])['ids'] ?? null;
        AppNotification::where('user_id', $r->user()->id)->whereNull('read_at')->when($ids, fn ($q) => $q->whereIn('id', $ids))->update(['read_at' => now()]);

        return response()->json(['message' => 'Marked as read.']);
    }
}
