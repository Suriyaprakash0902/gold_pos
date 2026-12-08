<?php

namespace App\Http\Middleware;

use App\Models\Subscription;
use App\Models\SupportSession;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Access\AccessService;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Establishes tenant + location context from the AUTHENTICATED user only.
 * The X-Location-Id header is merely a selection that is verified against assignments on every request.
 */
class InitializeTenantContext
{
    public function __construct(private TenantContext $ctx, private AccessService $access) {}

    public function handle(Request $request, Closure $next): Response
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }
        if (! $user->isActive()) {
            Auth::guard('web')->logout();

            return response()->json(['message' => 'Your account is not active.', 'code' => 'account_inactive'], 403);
        }

        // Super-admin: only via an explicit, time-limited, read-only support session.
        if ($user->is_super_admin) {
            $sid = (int) $request->header('X-Support-Session');
            $support = $sid ? $this->ctx->asPlatform(fn () => SupportSession::whereKey($sid)->where('super_admin_id', $user->id)
                ->whereNull('ended_at')->where('expires_at', '>', now())->first()) : null;
            if (! $support) {
                return response()->json(['message' => 'Platform administrators can access business data only through a support session.', 'code' => 'support_session_required'], 403);
            }
            $this->ctx->setTenant((int) $support->tenant_id, $user->id);
            $locations = \App\Models\BusinessLocation::pluck('id')->map(fn ($v) => (int) $v)->all();
            $loc = (int) $request->header('X-Location-Id') ?: ($locations[0] ?? null);
            $this->ctx->setLocation(in_array($loc, $locations, true) ? $loc : ($locations[0] ?? null), $locations);
            if (! in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
                return response()->json(['message' => 'Support sessions are read-only.', 'code' => 'support_read_only'], 403);
            }
            $this->ctx->setReadOnly(true, $support->id);

            return $next($request);
        }

        $tenant = Tenant::find($user->tenant_id);
        if (! $tenant || ! $tenant->isActive()) {
            return response()->json(['message' => 'This business account is suspended. Please contact support.', 'code' => 'tenant_suspended'], 403);
        }
        $this->ctx->setTenant($tenant->id, $user->id);

        // Subscription expiry with grace period: read-only after expiry, blocked after grace.
        $sub = Subscription::orderByDesc('ends_on')->first();
        if ($sub) {
            $graceEnd = $sub->ends_on->copy()->endOfDay()->addDays($sub->grace_days);
            if (now()->greaterThan($graceEnd)) {
                if (! $request->is('api/v1/me', 'api/v1/auth/*')) {
                    return response()->json(['message' => 'Subscription expired. Please renew to continue.', 'code' => 'subscription_expired'], 402);
                }
            }
        }

        $allowed = $this->access->locationIds($user);
        $requested = $request->header('X-Location-Id');
        $loc = null;
        if ($requested !== null && $requested !== '' && $requested !== 'null') {
            $loc = (int) $requested;
            if (! in_array($loc, $allowed, true)) {
                return response()->json(['message' => 'You are not assigned to this location.', 'code' => 'location_forbidden'], 403);
            }
        } elseif (count($allowed) === 1) {
            $loc = $allowed[0];
        } elseif ($user->default_location_id && in_array((int) $user->default_location_id, $allowed, true)) {
            $loc = (int) $user->default_location_id;
        }
        $this->ctx->setLocation($loc, $allowed);

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        $this->ctx->clear();
    }
}
