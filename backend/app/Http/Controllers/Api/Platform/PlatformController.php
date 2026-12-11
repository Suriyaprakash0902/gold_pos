<?php

namespace App\Http\Controllers\Api\Platform;

use App\Http\Controllers\Api\ApiController;
use App\Models\AuditLog;
use App\Models\LoginActivity;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\SupportSession;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Audit\AuditService;
use App\Services\Platform\TenantProvisioner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/** Super-admin platform API. Runs with app.platform = on (cross-tenant RLS visibility) – read carefully. */
class PlatformController extends ApiController
{
    private const HEX_COLOR = '/^#[0-9a-fA-F]{6}$/';

    public function __construct(private AuditService $audit, private TenantProvisioner $provisioner) {}

    public function dashboard(): JsonResponse
    {
        $today = now('Asia/Kolkata')->startOfDay()->utc();

        return $this->ok([
            'tenants' => ['total' => Tenant::count(), 'active' => Tenant::where('status', 'active')->count(), 'suspended' => Tenant::where('status', 'suspended')->count()],
            'locations' => DB::table('business_locations')->whereNull('deleted_at')->count(),
            'users' => User::where('is_super_admin', false)->count(),
            'active_users_today' => LoginActivity::where('event', 'login')->where('created_at', '>=', $today)->distinct('user_id')->count('user_id'),
            'subscriptions' => [
                'active' => Subscription::withoutGlobalScopes()->where('status', 'active')->where('ends_on', '>=', now()->toDateString())->count(),
                'expiring_30d' => Subscription::withoutGlobalScopes()->where('status', 'active')->whereBetween('ends_on', [now()->toDateString(), now()->addDays(30)->toDateString()])->count(),
                'expired' => Subscription::withoutGlobalScopes()->where('ends_on', '<', now()->toDateString())->count(),
            ],
            'volume_today' => DB::table('sales')->whereIn('status', ['finalized', 'partially_returned', 'returned'])->where('finalized_at', '>=', $today)
                ->selectRaw('COUNT(*) AS invoices, COALESCE(SUM(invoice_total),0) AS total')->first(),
            'tenant_usage' => DB::table('tenants as t')->whereNull('t.deleted_at')
                ->selectRaw("t.id, t.name, t.status,
                    (SELECT COUNT(*) FROM business_locations l WHERE l.tenant_id = t.id AND l.deleted_at IS NULL) AS locations,
                    (SELECT COUNT(*) FROM users u WHERE u.tenant_id = t.id AND u.deleted_at IS NULL) AS users,
                    (SELECT COUNT(*) FROM sales s WHERE s.tenant_id = t.id AND s.finalized_at >= now() - interval '30 days') AS invoices_30d,
                    (SELECT COALESCE(SUM(invoice_total),0) FROM sales s WHERE s.tenant_id = t.id AND s.status IN ('finalized','partially_returned','returned') AND s.finalized_at >= now() - interval '30 days') AS sales_30d")
                ->orderByDesc('sales_30d')->limit(20)->get(),
            'failed_jobs' => DB::table('failed_jobs')->count(),
            'failed_logins_24h' => LoginActivity::where('event', 'login_failed')->where('created_at', '>=', now()->subDay())->count(),
            'recent_activity' => AuditLog::with('actor:id,name')->whereNull('tenant_id')->latest('id')->limit(10)->get(),
            'health' => ['database' => true, 'queue_pending' => DB::table('jobs')->count(), 'php' => PHP_VERSION],
        ]);
    }

    public function tenants(Request $r): JsonResponse
    {
        $q = Tenant::query()->with('subscription.plan:id,name')
            ->when($r->query('q'), fn ($q, $s) => $q->where(fn ($q) => $q->where('name', 'ilike', "%{$s}%")->orWhere('code', 'ilike', "%{$s}%")))
            ->when($r->query('status'), fn ($q, $v) => $q->where('status', $v))
            ->withCount(['locations', 'users']);

        return $this->page($q, $r, null, ['id', 'name', 'created_at'], 'name');
    }

    public function showTenant(Tenant $tenant): JsonResponse
    {
        return $this->ok($tenant->load(['locations', 'subscription.plan'])->toArray() + [
            'users' => User::where('tenant_id', $tenant->id)->get(['id', 'name', 'email', 'status', 'last_login_at']),
            'subscriptions' => Subscription::withoutGlobalScopes()->with('plan:id,name')->where('tenant_id', $tenant->id)->orderByDesc('ends_on')->get(),
        ]);
    }

    public function storeTenant(Request $r): JsonResponse
    {
        $d = $r->validate([
            'name' => ['required', 'string', 'max:160'], 'code' => ['required', 'alpha_dash', 'max:30', 'unique:tenants,code'],
            'legal_name' => ['nullable', 'string', 'max:200'], 'gstin' => ['nullable', 'regex:/^\d{2}[A-Z]{5}\d{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/'],
            'pan' => ['nullable', 'regex:/^[A-Z]{5}\d{4}[A-Z]$/'], 'address' => ['nullable', 'string', 'max:500'], 'phone' => ['nullable', 'string', 'max:20'], 'email' => ['nullable', 'email'],
            'location.name' => ['required', 'string', 'max:160'], 'location.code' => ['required', 'alpha_dash', 'max:20'],
            'location.invoice_prefix' => ['required', 'alpha_num', 'max:8'], 'location.state_code' => ['nullable', 'digits:2'],
            'location.address' => ['nullable', 'string', 'max:500'], 'location.city' => ['nullable', 'string', 'max:80'], 'location.gstin' => ['nullable', 'string', 'size:15'],
            'location.theme_color' => ['nullable', 'regex:'.self::HEX_COLOR],
            'admin.name' => ['required', 'string', 'max:120'], 'admin.email' => ['required', 'email', 'unique:users,email'],
            'admin.password' => ['required', Password::min(10)->mixedCase()->numbers()],
            'plan_id' => ['required', 'exists:subscription_plans,id'], 'ends_on' => ['required', 'date', 'after:today'],
        ]);
        $tenant = $this->provisioner->create(
            collect($d)->only(['name', 'code', 'legal_name', 'gstin', 'pan', 'address', 'phone', 'email'])->all() + ['state_code' => $d['location']['state_code'] ?? null],
            $d['location'], $d['admin'], ['plan_id' => $d['plan_id'], 'starts_on' => now()->toDateString(), 'ends_on' => $d['ends_on']],
        );
        $this->audit->log('platform.tenant_created', $tenant, null, ['name' => $tenant->name, 'admin' => $d['admin']['email']]);

        return $this->ok($tenant, 201);
    }

    public function updateTenant(Request $r, Tenant $tenant): JsonResponse
    {
        $d = $r->validate(['name' => ['required', 'string', 'max:160'], 'legal_name' => ['nullable', 'string', 'max:200'],
            'gstin' => ['nullable', 'string', 'size:15'], 'pan' => ['nullable', 'string', 'size:10'], 'address' => ['nullable', 'string', 'max:500'],
            'phone' => ['nullable', 'string', 'max:20'], 'email' => ['nullable', 'email']]);
        $old = $tenant->toArray();
        $tenant->fill($d)->save();
        $this->audit->log('platform.tenant_updated', $tenant, $old, $tenant->toArray());

        return $this->ok($tenant);
    }

    public function setTenantStatus(Request $r, Tenant $tenant): JsonResponse
    {
        $d = $r->validate(['status' => ['required', Rule::in(['active', 'suspended'])], 'reason' => ['required', 'string', 'max:500']]);
        $tenant->forceFill(['status' => $d['status'], 'suspension_reason' => $d['status'] === 'suspended' ? $d['reason'] : null])->save();
        if ($d['status'] === 'suspended') {
            DB::table('sessions')->whereIn('user_id', User::where('tenant_id', $tenant->id)->pluck('id'))->delete();
        }
        $this->audit->log('platform.tenant_'.$d['status'], $tenant, null, null, $d['reason']);

        return $this->ok($tenant);
    }

    public function addLocation(Request $r, Tenant $tenant): JsonResponse
    {
        $d = $r->validate(['name' => ['required', 'string', 'max:160'], 'code' => ['required', 'alpha_dash', 'max:20'], 'invoice_prefix' => ['required', 'alpha_num', 'max:8'],
            'state_code' => ['nullable', 'digits:2'], 'address' => ['nullable', 'string', 'max:500'], 'city' => ['nullable', 'string', 'max:80'],
            'theme_color' => ['nullable', 'regex:'.self::HEX_COLOR],
            'admin_user_ids' => ['nullable', 'array'], 'admin_user_ids.*' => ['integer']]);
        $loc = $this->ctx()->runAs($tenant->id, function () use ($d, $tenant) {
            $sub = Subscription::with('plan')->orderByDesc('ends_on')->first();
            $limit = $sub?->max_locations_override ?? $sub?->plan?->max_locations;
            if ($limit && \App\Models\BusinessLocation::count() >= $limit) {
                abort(422, "Plan limit of {$limit} locations reached.");
            }
            $loc = \App\Models\BusinessLocation::create(collect($d)->except('admin_user_ids')->all() + ['is_active' => true]);
            $reg = new \App\Models\CashRegister();
            $reg->forceFill(['location_id' => $loc->id, 'name' => 'Counter 1', 'is_active' => true]);
            \App\Models\CashRegister::withoutEvents(fn () => $reg->forceFill(['tenant_id' => $tenant->id])->save());
            foreach ($d['admin_user_ids'] ?? [] as $uid) {
                $u = User::where('tenant_id', $tenant->id)->findOrFail($uid);
                \App\Models\UserLocationAssignment::firstOrCreate(['user_id' => $u->id, 'location_id' => $loc->id]);
                $u->bumpPermissionsVersion();
            }

            return $loc;
        });
        $this->audit->log('platform.location_created', $loc, null, $d);

        return $this->ok($loc, 201);
    }

    /** Theme colour is platform-controlled: business admins inherit it and cannot change it. */
    public function setLocationTheme(Request $r, Tenant $tenant, int $location): JsonResponse
    {
        $d = $r->validate(['theme_color' => ['nullable', 'regex:'.self::HEX_COLOR]]);
        [$loc, $old] = $this->ctx()->runAs($tenant->id, function () use ($location, $d) {
            $loc = \App\Models\BusinessLocation::findOrFail($location);
            $old = $loc->theme_color;
            $loc->forceFill(['theme_color' => $d['theme_color'] ?? null])->save();

            return [$loc, $old];
        });
        $this->audit->log('platform.location_theme_changed', $loc, ['theme_color' => $old], ['theme_color' => $loc->theme_color]);

        return $this->ok($loc);
    }

    // ---------------------------------------------------------------- plans & subscriptions

    public function plans(): JsonResponse
    {
        return $this->ok(SubscriptionPlan::orderBy('price_yearly')->get());
    }

    public function savePlan(Request $r, ?int $id = null): JsonResponse
    {
        $plan = $id ? SubscriptionPlan::findOrFail($id) : new SubscriptionPlan();
        $d = $r->validate(['code' => ['required', 'alpha_dash', 'max:40', Rule::unique('subscription_plans')->ignore($plan->id)], 'name' => ['required', 'string', 'max:120'],
            'price_monthly' => ['required', 'numeric', 'min:0'], 'price_yearly' => ['required', 'numeric', 'min:0'],
            'max_locations' => ['required', 'integer', 'min:1'], 'max_users' => ['required', 'integer', 'min:1'], 'features' => ['array'], 'is_active' => ['boolean']]);
        $plan->fill($d)->save();
        $this->audit->log('platform.plan_saved', $plan, null, $d);

        return $this->ok($plan, $id ? 200 : 201);
    }

    public function renewSubscription(Request $r, Tenant $tenant): JsonResponse
    {
        $d = $r->validate(['plan_id' => ['required', 'exists:subscription_plans,id'], 'starts_on' => ['required', 'date'], 'ends_on' => ['required', 'date', 'after:starts_on'],
            'grace_days' => ['nullable', 'integer', 'min:0', 'max:60'], 'max_locations_override' => ['nullable', 'integer', 'min:1'], 'max_users_override' => ['nullable', 'integer', 'min:1'], 'notes' => ['nullable', 'string']]);
        $sub = $this->ctx()->runAs($tenant->id, fn () => Subscription::create($d + ['status' => 'active', 'grace_days' => $d['grace_days'] ?? 7]));
        $this->audit->log('platform.subscription_renewed', $sub, null, $d);

        return $this->ok($sub, 201);
    }

    // ---------------------------------------------------------------- monitoring

    public function auditLogs(Request $r): JsonResponse
    {
        $q = AuditLog::with(['actor:id,name'])->when($r->query('tenant_id'), fn ($q, $v) => $q->where('tenant_id', $v))
            ->when($r->query('action'), fn ($q, $v) => $q->where('action', 'like', $v.'%'));

        return $this->page($q, $r, null, ['id'], '-id');
    }

    public function loginActivity(Request $r): JsonResponse
    {
        $q = LoginActivity::with('user:id,name')->when($r->query('event'), fn ($q, $v) => $q->where('event', $v))->when($r->query('tenant_id'), fn ($q, $v) => $q->where('tenant_id', $v));

        return $this->page($q, $r, null, ['id'], '-id');
    }

    public function failedJobs(): JsonResponse
    {
        return $this->ok(DB::table('failed_jobs')->orderByDesc('id')->limit(100)->get(['id', 'uuid', 'queue', 'failed_at', DB::raw('LEFT(exception, 500) AS exception')]));
    }

    // ---------------------------------------------------------------- audited support access (read-only)

    public function startSupport(Request $r, Tenant $tenant): JsonResponse
    {
        $d = $r->validate(['reason' => ['required', 'string', 'min:10', 'max:500'], 'minutes' => ['required', 'integer', 'min:5', 'max:120']]);
        $s = SupportSession::create(['tenant_id' => $tenant->id, 'super_admin_id' => $r->user()->id, 'reason' => $d['reason'], 'access_mode' => 'read_only',
            'starts_at' => now(), 'expires_at' => now()->addMinutes($d['minutes'])]);
        $this->audit->log('platform.support_started', $s, null, ['tenant_id' => $tenant->id, 'minutes' => $d['minutes']], $d['reason']);
        $this->ctx()->runAs($tenant->id, fn () => \App\Models\AuditLog::create(['tenant_id' => $tenant->id, 'actor_id' => $r->user()->id, 'action' => 'support_access.started',
            'entity_type' => 'SupportSession', 'entity_id' => $s->id, 'reason' => $d['reason'], 'ip_address' => $r->ip(), 'request_id' => $r->attributes->get('request_id')]));

        return $this->ok($s, 201);
    }

    public function endSupport(Request $r, SupportSession $session): JsonResponse
    {
        if ((int) $session->super_admin_id !== $r->user()->id) {
            abort(403);
        }
        $session->forceFill(['ended_at' => now()])->save();
        $this->audit->log('platform.support_ended', $session);

        return response()->json(['message' => 'Support session ended.']);
    }
}
