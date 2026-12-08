<?php

namespace App\Providers;

use App\Support\Database\TenantSchema;
use App\Support\Tenancy\TenantContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        TenantSchema::registerMacros();
        $this->app->singleton(TenantContext::class);
    }

    public function boot(): void
    {
        // Mass-assignment & lazy-loading safety nets.
        Model::preventLazyLoading(! $this->app->isProduction());
        Model::preventSilentlyDiscardingAttributes(! $this->app->isProduction());

        RateLimiter::for('api', fn (Request $r) => Limit::perMinute(240)->by($r->user()?->id ?: $r->ip()));
        RateLimiter::for('login', fn (Request $r) => [
            Limit::perMinute(10)->by($r->ip()),
            Limit::perMinute(5)->by(strtolower((string) $r->input('email')).'|'.$r->ip()),
        ]);
        RateLimiter::for('exports', fn (Request $r) => Limit::perMinute(10)->by($r->user()?->id ?: $r->ip()));

        \App\Services\Approvals\ApprovalHandlers::register();

        // Never let tenant context survive a queue job (long-lived worker connections).
        $clear = fn () => app(TenantContext::class)->clear();
        Event::listen(JobProcessed::class, $clear);
        Event::listen(JobFailed::class, $clear);
    }
}
