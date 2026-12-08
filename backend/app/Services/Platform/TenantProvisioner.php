<?php

namespace App\Services\Platform;

use App\Models\BusinessLocation;
use App\Models\CashRegister;
use App\Models\Category;
use App\Models\ExpenseCategory;
use App\Models\Metal;
use App\Models\Permission;
use App\Models\Purity;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Subscription;
use App\Models\TaxRate;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserLocationAssignment;
use App\Models\UserRoleAssignment;
use App\Services\Access\AccessService;
use App\Services\Finance\JournalService;
use App\Support\Decimal\Dec;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

class TenantProvisioner
{
    public const GOLD_PURITIES = [['24K', 24, '999.000', true], ['22K', 22, '916.000', false], ['20K', 20, '833.000', false], ['18K', 18, '750.000', false], ['16K', 16, '667.000', false], ['14K', 14, '585.000', false], ['9K', 9, '375.000', false]];
    public const SILVER_PURITIES = [['999', null, '999.000', true], ['925', null, '925.000', false], ['800', null, '800.000', false]];
    public const GOLD_CATEGORIES = ['Chain' => ['Rope Chain', 'Box Chain'], 'Ring' => ['Ladies Ring', 'Gents Ring'], 'Necklace' => ['Short Necklace', 'Long Haram'], 'Bangle' => [], 'Bracelet' => [], 'Earrings' => ['Studs', 'Jhumka'], 'Pendant' => [], 'Coin' => [], 'Bar' => [], 'Other Jewellery' => []];
    public const SILVER_CATEGORIES = ['Anklet' => [], 'Chain' => [], 'Ring' => [], 'Bracelet' => [], 'Coin' => [], 'Bar' => [], 'Silver Utensils' => ['Plate', 'Glass', 'Pooja Items'], 'Other Jewellery' => []];

    public function __construct(private TenantContext $ctx) {}

    /** Global permission catalogue (idempotent). */
    public static function syncPermissions(): void
    {
        foreach (AccessService::catalogue() as $p) {
            Permission::updateOrCreate(['key' => $p['key']], $p);
        }
    }

    /**
     * @param  array  $t  tenant fields; $loc first location; $admin {name,email,password}; $sub {plan_id, starts_on, ends_on}
     */
    public function create(array $t, array $loc, array $admin, array $sub): Tenant
    {
        self::syncPermissions();

        return DB::transaction(function () use ($t, $loc, $admin, $sub) {
            $tenant = new Tenant();
            $tenant->forceFill($t + ['status' => 'active', 'currency' => 'INR', 'timezone' => 'Asia/Kolkata', 'settings' => []])->save();

            return $this->ctx->runAs($tenant->id, function () use ($tenant, $loc, $admin, $sub) {
                Subscription::create($sub + ['status' => 'active', 'billing_cycle' => 'yearly', 'grace_days' => 7]);
                $location = BusinessLocation::create($loc + ['is_active' => true]);
                $this->ctx->setLocation($location->id, [$location->id]);
                $reg = new CashRegister();
                $reg->forceFill(['location_id' => $location->id, 'name' => 'Counter 1', 'is_active' => true])->save();
                $this->seedMasters();
                $roles = $this->seedRoles();

                $user = new User();
                $user->forceFill(['tenant_id' => $tenant->id, 'name' => $admin['name'], 'email' => strtolower($admin['email']), 'phone' => $admin['phone'] ?? null,
                    'password' => $admin['password'], 'status' => 'active', 'default_location_id' => $location->id, 'password_changed_at' => now()])->save();
                UserLocationAssignment::create(['user_id' => $user->id, 'location_id' => $location->id]);
                UserRoleAssignment::create(['user_id' => $user->id, 'role_id' => $roles['Business Admin']->id, 'location_id' => null]);

                return $tenant;
            });
        });
    }

    public function seedMasters(): void
    {
        $gold = Metal::firstOrCreate(['code' => 'gold'], ['name' => 'Gold', 'sort' => 1, 'is_active' => true]);
        $silver = Metal::firstOrCreate(['code' => 'silver'], ['name' => 'Silver', 'sort' => 2, 'is_active' => true]);
        foreach ([[$gold, self::GOLD_PURITIES], [$silver, self::SILVER_PURITIES]] as [$metal, $list]) {
            foreach ($list as $i => [$label, $karat, $fineness, $ref]) {
                Purity::firstOrCreate(['metal_id' => $metal->id, 'label' => $label], [
                    'karat' => $karat, 'fineness' => $fineness, 'conversion_factor' => Dec::round(Dec::div($fineness, '1000'), 8),
                    'is_reference' => $ref, 'is_active' => true, 'sort' => $i,
                ]);
            }
        }
        foreach ([[$gold, self::GOLD_CATEGORIES], [$silver, self::SILVER_CATEGORIES]] as [$metal, $cats]) {
            $i = 0;
            foreach ($cats as $name => $subs) {
                $c = Category::firstOrCreate(['metal_id' => $metal->id, 'parent_id' => null, 'name' => $name], ['code' => strtoupper(substr(preg_replace('/\W/', '', $name), 0, 3)), 'default_hsn' => in_array($name, ['Coin', 'Bar'], true) ? '7108' : ($name === 'Silver Utensils' ? '7114' : '7113'), 'sort' => $i++, 'is_active' => true]);
                foreach ($subs as $j => $s) {
                    Category::firstOrCreate(['metal_id' => $metal->id, 'parent_id' => $c->id, 'name' => $s], ['default_hsn' => $c->default_hsn, 'sort' => $j, 'is_active' => true]);
                }
            }
        }
        TaxRate::firstOrCreate(['hsn_code' => '7113', 'applies_to' => 'goods'], ['name' => 'Jewellery GST 3%', 'rate' => '3.000', 'is_default' => true, 'is_active' => true]);
        TaxRate::firstOrCreate(['hsn_code' => '7108', 'applies_to' => 'goods'], ['name' => 'Gold bullion / coin 3%', 'rate' => '3.000', 'is_active' => true]);
        TaxRate::firstOrCreate(['hsn_code' => '7114', 'applies_to' => 'goods'], ['name' => 'Silver articles 3%', 'rate' => '3.000', 'is_active' => true]);
        TaxRate::firstOrCreate(['hsn_code' => '9988', 'applies_to' => 'job_work'], ['name' => 'Job work 5%', 'rate' => '5.000', 'is_active' => true]);
        TaxRate::firstOrCreate(['hsn_code' => '9987', 'applies_to' => 'service'], ['name' => 'Repair service 18%', 'rate' => '18.000', 'is_active' => true]);
        foreach (['Rent', 'Salaries', 'Electricity', 'Hallmarking', 'Packing', 'Transport', 'Miscellaneous'] as $n) {
            ExpenseCategory::firstOrCreate(['name' => $n], ['is_active' => true]);
        }
        app(JournalService::class)->seedAccounts();
    }

    /** @return array<string, Role> */
    public function seedRoles(): array
    {
        $out = [];
        $ids = Permission::pluck('id', 'key');
        foreach (config('permissions.default_roles') as $name => $def) {
            $role = Role::firstOrCreate(['name' => $name], ['is_system' => true, 'description' => 'Default role',
                'max_discount_percent' => $def['max_discount_percent'], 'max_rate_override_percent' => $def['max_rate_override_percent']]);
            foreach (AccessService::expand($def['permissions']) as $key) {
                RolePermission::firstOrCreate(['role_id' => $role->id, 'permission_id' => $ids[$key]]);
            }
            $out[$name] = $role;
        }

        return $out;
    }
}
