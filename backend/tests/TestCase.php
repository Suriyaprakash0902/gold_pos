<?php

namespace Tests;

use App\Models\BusinessLocation;
use App\Models\Customer;
use App\Models\Metal;
use App\Models\Product;
use App\Models\Purity;
use App\Models\Role;
use App\Models\SubscriptionPlan;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserLocationAssignment;
use App\Models\UserRoleAssignment;
use App\Services\Finance\CashRegisterService;
use App\Services\Platform\TenantProvisioner;
use App\Services\Purchases\PurchaseService;
use App\Services\Rates\RateService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Str;

abstract class TestCase extends BaseTestCase
{
    use DatabaseTransactions {
        beginDatabaseTransaction as protected traitBeginDatabaseTransaction;
    }

    /** Concurrency tests need real commits visible to a second connection. */
    protected bool $transactional = true;

    public function beginDatabaseTransaction()
    {
        if ($this->transactional) {
            $this->traitBeginDatabaseTransaction();
        }
    }

    protected function ctx(): TenantContext
    {
        return app(TenantContext::class);
    }

    /**
     * Build a complete tenant: 2 locations, admin (all locations), rates for today, a supplier,
     * a customer, and products. Returns an array "world".
     */
    protected function world(string $code = null): array
    {
        $code ??= 't'.Str::lower(Str::random(6));
        $plan = SubscriptionPlan::firstOrCreate(['code' => 'test-plan'], ['name' => 'Test', 'price_monthly' => 0, 'price_yearly' => 0, 'max_locations' => 10, 'max_users' => 50, 'features' => [], 'is_active' => true]);
        $tenant = app(TenantProvisioner::class)->create(
            ['name' => "Tenant {$code}", 'code' => $code, 'state_code' => '33'],
            ['name' => 'Main', 'code' => 'MAIN', 'invoice_prefix' => 'M'.strtoupper(substr($code, 1, 3)), 'state_code' => '33'],
            ['name' => 'Admin', 'email' => "admin-{$code}@test.local", 'password' => 'Secret@12345'],
            ['plan_id' => $plan->id, 'starts_on' => now()->subDay()->toDateString(), 'ends_on' => now()->addYear()->toDateString()],
        );
        $admin = User::where('email', "admin-{$code}@test.local")->firstOrFail();
        $ctx = $this->ctx();
        $ctx->setTenant($tenant->id, $admin->id);
        $main = BusinessLocation::where('code', 'MAIN')->firstOrFail();
        $branch = BusinessLocation::create(['name' => 'Branch', 'code' => 'BR', 'invoice_prefix' => 'B'.strtoupper(substr($code, 1, 3)), 'state_code' => '33', 'is_active' => true]);
        UserLocationAssignment::create(['user_id' => $admin->id, 'location_id' => $branch->id]);
        $ctx->setLocation($branch->id, [$main->id, $branch->id]);
        $reg = new \App\Models\CashRegister();
        $reg->forceFill(['location_id' => $branch->id, 'name' => 'Counter 1', 'is_active' => true])->save();
        $admin->bumpPermissionsVersion();
        $ctx->setLocation($main->id, [$main->id, $branch->id]);

        $gold = Metal::where('code', 'gold')->first();
        $silver = Metal::where('code', 'silver')->first();
        $p = fn ($m, $l) => Purity::where('metal_id', $m->id)->where('label', $l)->first();
        app(RateService::class)->record([
            ['purity_id' => $p($gold, '24K')->id, 'rate_type' => 'sell', 'input_unit' => 'gram', 'input_value' => '7850'],
            ['purity_id' => $p($gold, '22K')->id, 'rate_type' => 'sell', 'input_unit' => 'gram', 'input_value' => '7200'],
            ['purity_id' => $p($gold, '24K')->id, 'rate_type' => 'buy', 'input_unit' => 'gram', 'input_value' => '7650'],
            ['purity_id' => $p($silver, '999')->id, 'rate_type' => 'sell', 'input_unit' => 'kg', 'input_value' => '98000'],
            ['purity_id' => $p($silver, '999')->id, 'rate_type' => 'buy', 'input_unit' => 'kg', 'input_value' => '94000'],
        ], null, now()->subMinute()->toIso8601String(), 'test', $admin->id);

        $cat = \App\Models\Category::where('metal_id', $gold->id)->whereNull('parent_id')->where('name', 'Chain')->first();
        $tagged = Product::create(['name' => 'Chain 22K', 'sku' => 'CH-'.$code, 'metal_id' => $gold->id, 'category_id' => $cat->id, 'purity_id' => $p($gold, '22K')->id,
            'stock_type' => 'tagged', 'va_type' => 'percent', 'va_value' => '12', 'making_type' => 'per_gram', 'making_value' => '350', 'status' => 'active']);
        $bulk = Product::create(['name' => 'Bulk 22K', 'sku' => 'BK-'.$code, 'metal_id' => $gold->id, 'category_id' => $cat->id, 'purity_id' => $p($gold, '22K')->id,
            'stock_type' => 'bulk', 'va_type' => 'percent', 'va_value' => '10', 'making_type' => 'per_gram', 'making_value' => '300', 'status' => 'active']);
        $supplier = Supplier::create(['name' => 'Supplier '.$code, 'state_code' => '33', 'is_active' => true]);
        $customer = Customer::create(['name' => 'Customer '.$code, 'mobile' => '9'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT), 'state_code' => '33', 'credit_limit' => '100000']);

        // Opening stock at MAIN: 2 tags (10 g, 12 g) + 100 g bulk at cost 6950/g.
        $purchase = app(PurchaseService::class)->save(['supplier_id' => $supplier->id, 'action' => 'finalize', 'items' => [
            ['product_id' => $tagged->id, 'tag_number' => "TG1-{$code}", 'gross_weight' => '10.000', 'rate' => '6950', 'tax_rate' => '3'],
            ['product_id' => $tagged->id, 'tag_number' => "TG2-{$code}", 'gross_weight' => '12.000', 'rate' => '6950', 'tax_rate' => '3'],
            ['product_id' => $bulk->id, 'quantity' => '1', 'gross_weight' => '100.000', 'rate' => '6950', 'tax_rate' => '3'],
        ]], $admin);

        $tags = \App\Models\ProductTag::where('product_id', $tagged->id)->orderBy('tag_number')->get();

        return compact('tenant', 'admin', 'main', 'branch', 'gold', 'silver', 'tagged', 'bulk', 'supplier', 'customer', 'purchase', 'tags');
    }

    /** Create a staff user with a default role at given locations. */
    protected function staff(array $w, string $roleName, array $locationIds, ?int $roleLocation = null): User
    {
        $u = new User();
        $u->forceFill(['tenant_id' => $w['tenant']->id, 'name' => $roleName.' user', 'email' => Str::random(8).'@test.local', 'password' => 'Secret@12345', 'status' => 'active', 'default_location_id' => $locationIds[0]])->save();
        foreach ($locationIds as $l) {
            UserLocationAssignment::create(['user_id' => $u->id, 'location_id' => $l]);
        }
        UserRoleAssignment::create(['user_id' => $u->id, 'role_id' => Role::where('name', $roleName)->value('id'), 'location_id' => $roleLocation]);

        return $u;
    }

    /**
     * The middleware clears tenant context when a request terminates (as in production).
     * Restore the test's own context afterwards so assertions can query models.
     */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        $ctx = $this->ctx();
        $snap = [$ctx->tenantId(), $ctx->userId(), $ctx->locationId(), $ctx->allowedLocationIds()];
        $response = parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
        if ($snap[0]) {
            $ctx->setTenant($snap[0], $snap[1]);
            $ctx->setLocation($snap[2], $snap[3]);
        }

        return $response;
    }

    /** Authenticated JSON request at a location (+ optional idempotency key). */
    protected function as(User $user, int $locationId, ?string $idem = null): static
    {
        $headers = ['X-Location-Id' => (string) $locationId, 'Accept' => 'application/json'];
        if ($idem) {
            $headers['Idempotency-Key'] = $idem;
        }
        // Sanctum's RequestGuard caches the first resolved user per app instance; tests reuse the app.
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'web')->withHeaders($headers);
    }

    /** Set service-level context directly (for service tests). */
    protected function inContext(array $w, User $user, int $locationId): void
    {
        $this->ctx()->setTenant($w['tenant']->id, $user->id);
        $this->ctx()->setLocation($locationId, app(\App\Services\Access\AccessService::class)->locationIds($user));
        $this->actingAs($user, 'web');
    }

    protected function openRegister(array $w, User $user, int $locationId, string $cash = '10000'): void
    {
        $this->inContext($w, $user, $locationId);
        $reg = \App\Models\CashRegister::where('location_id', $locationId)->first();
        app(CashRegisterService::class)->open($reg->id, $cash, null);
    }
}
