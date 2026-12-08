<?php

namespace Database\Seeders;

use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\Platform\TenantProvisioner;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        TenantProvisioner::syncPermissions();

        foreach ([
            ['code' => 'starter', 'name' => 'Starter', 'price_monthly' => '999', 'price_yearly' => '9999', 'max_locations' => 1, 'max_users' => 5],
            ['code' => 'growth', 'name' => 'Growth', 'price_monthly' => '2499', 'price_yearly' => '24999', 'max_locations' => 5, 'max_users' => 25],
            ['code' => 'enterprise', 'name' => 'Enterprise', 'price_monthly' => '6999', 'price_yearly' => '69999', 'max_locations' => 50, 'max_users' => 500],
        ] as $p) {
            SubscriptionPlan::updateOrCreate(['code' => $p['code']], $p + ['features' => [], 'is_active' => true]);
        }

        if (! User::where('email', env('SUPER_ADMIN_EMAIL', 'superadmin@swarnapos.local'))->exists()) {
            $u = new User();
            $u->forceFill([
                'name' => 'Platform Admin', 'email' => env('SUPER_ADMIN_EMAIL', 'superadmin@swarnapos.local'),
                'password' => env('SUPER_ADMIN_PASSWORD', 'SuperAdmin@2026'), 'is_super_admin' => true, 'status' => 'active',
            ])->save();
        }

        if (app()->environment(['local', 'development', 'testing']) && ! env('SKIP_DEMO')) {
            $this->call(DemoSeeder::class);
        }
    }
}
