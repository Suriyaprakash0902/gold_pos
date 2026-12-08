<?php

namespace App\Http\Middleware;

use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Platform namespace: super-admins only, MFA mandatory, platform RLS context for this request only. */
class EnsurePlatformAdmin
{
    public function __construct(private TenantContext $ctx) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user || ! $user->is_super_admin || ! $user->isActive()) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }
        $mfaRoutes = $request->is('api/platform/v1/mfa/*');
        // Mandatory in production. Can be switched off ONLY outside production (local demo convenience).
        $mfaRequired = app()->isProduction() || (bool) config('auth.platform_mfa_required', true);
        if (! $mfaRequired) {
            $this->ctx->enablePlatform($user->id);

            return $next($request);
        }
        if (! $user->mfa_enabled && ! $mfaRoutes) {
            return response()->json(['message' => 'Set up two-factor authentication to continue.', 'code' => 'mfa_setup_required'], 403);
        }
        if ($user->mfa_enabled && ! $request->session()->get('mfa_passed') && ! $mfaRoutes) {
            return response()->json(['message' => 'Two-factor verification required.', 'code' => 'mfa_required'], 403);
        }
        $this->ctx->enablePlatform($user->id);

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        $this->ctx->clear();
    }
}
