<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Models\BusinessLocation;
use App\Models\LoginActivity;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Rates\RateService;
use App\Support\Security\Totp;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class AuthController extends ApiController
{
    private const MAX_ATTEMPTS = 5;
    private const LOCK_MINUTES = 15;

    private function logActivity(?User $user, string $email, string $event, Request $r): void
    {
        app(TenantContext::class)->asPlatform(fn () => LoginActivity::create([
            'tenant_id' => $user?->tenant_id, 'user_id' => $user?->id, 'email' => substr($email, 0, 160), 'event' => $event,
            'ip_address' => $r->ip(), 'user_agent' => substr((string) $r->userAgent(), 0, 500),
        ]));
    }

    public function login(Request $r): JsonResponse
    {
        if (! $r->hasSession()) {
            // The SPA origin is not in SANCTUM_STATEFUL_DOMAINS, so Sanctum did not start a cookie session.
            return response()->json([
                'message' => 'Sign-in is not allowed from this address ('.($r->headers->get('origin') ?? $r->headers->get('referer') ?? 'unknown').'). Add it to SANCTUM_STATEFUL_DOMAINS.',
                'code' => 'origin_not_trusted',
            ], 400);
        }
        $data = $r->validate([
            'email' => ['required', 'email', 'max:160'],
            'password' => ['required', 'string', 'max:200'],
            'mfa_code' => ['nullable', 'string', 'max:10'],
        ]);
        $email = strtolower(trim($data['email']));
        $user = User::where('email', $email)->first();
        $fail = function (string $msg = 'Invalid email or password.') use ($user, $email, $r) {
            $this->logActivity($user, $email, 'login_failed', $r);
            throw ValidationException::withMessages(['email' => $msg]);
        };

        if (! $user) {
            Hash::check($data['password'], '$argon2id$v=19$m=65536,t=4,p=1$c29tZXNhbHQ$ZHVtbXk'); // equalise timing
            $fail();
        }
        if ($user->locked_until && $user->locked_until->isFuture()) {
            $fail('Account locked due to failed attempts. Try again after '.$user->locked_until->setTimezone('Asia/Kolkata')->format('h:i A').'.');
        }
        if (! Hash::check($data['password'], $user->password)) {
            $count = $user->failed_login_count + 1;
            $user->forceFill(['failed_login_count' => $count, 'locked_until' => $count >= self::MAX_ATTEMPTS ? now()->addMinutes(self::LOCK_MINUTES) : null])->save();
            $fail($count >= self::MAX_ATTEMPTS ? 'Too many failed attempts. Account locked for '.self::LOCK_MINUTES.' minutes.' : 'Invalid email or password.');
        }
        if ($user->status !== 'active') {
            $fail('Your account is '.$user->status.'. Contact your administrator.');
        }
        if (! $user->is_super_admin) {
            $tenant = Tenant::find($user->tenant_id);
            if (! $tenant || ! $tenant->isActive()) {
                $fail('This business account is suspended. Please contact support.');
            }
        }
        $mfaPassed = false;
        if ($user->mfa_enabled) {
            if (empty($data['mfa_code'])) {
                return response()->json(['message' => 'Enter the 6-digit code from your authenticator app.', 'code' => 'mfa_required'], 200);
            }
            if (! Totp::verify((string) $user->mfa_secret, $data['mfa_code'])) {
                $fail('Invalid authentication code.');
            }
            $mfaPassed = true;
        }
        if (Hash::needsRehash($user->password)) {
            $user->forceFill(['password' => $data['password']])->save();
        }

        Auth::guard('web')->login($user);
        $r->session()->regenerate();
        $r->session()->put('mfa_passed', $mfaPassed);
        $user->forceFill(['failed_login_count' => 0, 'locked_until' => null, 'last_login_at' => now()])->save();
        $this->logActivity($user, $email, 'login', $r);

        return response()->json(['message' => 'Logged in.', 'data' => ['is_super_admin' => $user->is_super_admin]]);
    }

    public function logout(Request $r): JsonResponse
    {
        $user = $r->user();
        if ($user) {
            $this->logActivity($user, $user->email, 'logout', $r);
        }
        Auth::guard('web')->logout();
        $r->session()->invalidate();
        $r->session()->regenerateToken();

        return response()->json(['message' => 'Logged out.']);
    }

    /** Everything the SPA needs to render navigation for the current context. */
    public function me(Request $r): JsonResponse
    {
        $user = $r->user();
        $ctx = $this->ctx();
        if ($user->is_super_admin && ! $ctx->hasTenant()) {
            return $this->ok(['user' => $user->only(['id', 'name', 'email', 'is_super_admin', 'mfa_enabled'])]);
        }
        $tenant = Tenant::find($ctx->tenantId());
        $locations = BusinessLocation::assigned()->orderBy('name')->get(['id', 'name', 'code', 'city', 'state_code', 'gstin', 'invoice_prefix', 'address', 'phone', 'theme_color']);
        $sub = Subscription::with('plan:id,name,code')->orderByDesc('ends_on')->first();

        return $this->ok([
            'user' => $user->only(['id', 'name', 'email', 'phone', 'is_super_admin', 'mfa_enabled']),
            'tenant' => $tenant->only(['id', 'name', 'code', 'legal_name', 'gstin', 'logo_path', 'currency', 'timezone', 'address', 'phone', 'email']) + ['settings' => $tenant->effectiveSettings()],
            'subscription' => $sub ? ['plan' => $sub->plan?->name, 'ends_on' => $sub->ends_on?->toDateString(), 'status' => $sub->status, 'grace_days' => $sub->grace_days] : null,
            'locations' => $locations,
            'current_location_id' => $ctx->locationId(),
            'permissions' => $this->access()->permissions($user, $ctx->locationId()),
            'limits' => $this->access()->limits($user),
            'support_session' => $ctx->supportSessionId(),
            'read_only' => $ctx->isReadOnly(),
        ]);
    }

    public function switchLocation(Request $r): JsonResponse
    {
        $data = $r->validate(['location_id' => ['required', 'integer']]);
        if (! in_array((int) $data['location_id'], $this->ctx()->allowedLocationIds(), true)) {
            abort(403, 'You are not assigned to this location.');
        }
        $r->user()->forceFill(['default_location_id' => $data['location_id']])->save();
        app(\App\Services\Audit\AuditService::class)->log('location.switched', 'BusinessLocation', null, ['location_id' => $data['location_id']], null, (int) $data['location_id']);

        return $this->ok(['location_id' => (int) $data['location_id'], 'permissions' => $this->access()->permissions($r->user(), (int) $data['location_id'])]);
    }

    public function changePassword(Request $r): JsonResponse
    {
        $data = $r->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', Password::min(10)->mixedCase()->numbers()],
        ]);
        $r->user()->forceFill(['password' => $data['password'], 'password_changed_at' => now()])->save();
        // Revoke all other sessions.
        \Illuminate\Support\Facades\DB::table('sessions')->where('user_id', $r->user()->id)->where('id', '<>', $r->session()->getId())->delete();
        $r->session()->regenerate();
        app(\App\Services\Audit\AuditService::class)->log('user.password_changed', $r->user());

        return response()->json(['message' => 'Password changed. Other sessions were signed out.']);
    }

    // ---- MFA (mandatory for super admin, optional for staff)

    public function mfaSetup(Request $r): JsonResponse
    {
        $user = $r->user();
        if ($user->mfa_enabled) {
            abort(422, 'Two-factor authentication is already enabled.');
        }
        $secret = Totp::generateSecret();
        $r->session()->put('mfa_pending_secret', $secret);

        return $this->ok(['secret' => $secret, 'otpauth_uri' => Totp::uri($secret, $user->email)]);
    }

    public function mfaEnable(Request $r): JsonResponse
    {
        $data = $r->validate(['code' => ['required', 'string']]);
        $secret = $r->session()->get('mfa_pending_secret');
        if (! $secret || ! Totp::verify($secret, $data['code'])) {
            throw ValidationException::withMessages(['code' => 'Invalid code. Check your authenticator app time.']);
        }
        $r->user()->forceFill(['mfa_secret' => $secret, 'mfa_enabled' => true])->save();
        $r->session()->forget('mfa_pending_secret');
        $r->session()->put('mfa_passed', true);

        return response()->json(['message' => 'Two-factor authentication enabled.']);
    }

    public function mfaVerify(Request $r): JsonResponse
    {
        $data = $r->validate(['code' => ['required', 'string']]);
        if (! Totp::verify((string) $r->user()->mfa_secret, $data['code'])) {
            throw ValidationException::withMessages(['code' => 'Invalid authentication code.']);
        }
        $r->session()->put('mfa_passed', true);

        return response()->json(['message' => 'Verified.']);
    }

    public function rates(): JsonResponse
    {
        return $this->ok(app(RateService::class)->current());
    }
}
