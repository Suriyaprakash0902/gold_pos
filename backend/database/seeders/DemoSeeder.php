<?php

namespace Database\Seeders;

use App\Models\BusinessLocation;
use App\Models\CashRegister;
use App\Models\Category;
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
use App\Services\Platform\TenantProvisioner;
use App\Services\Purchases\PurchaseService;
use App\Services\Rates\RateService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Seeder;

/**
 * DEVELOPMENT ONLY demo business: 2 locations, one user per default role, masters, rates and opening stock.
 * Password for every demo user: Demo@12345
 */
class DemoSeeder extends Seeder
{
    public const PASSWORD = 'Demo@12345';

    public function run(): void
    {
        if (Tenant::where('code', 'demo')->exists()) {
            return;
        }
        $ctx = app(TenantContext::class);
        $plan = SubscriptionPlan::where('code', 'growth')->firstOrFail();
        $tenant = app(TenantProvisioner::class)->create(
            ['name' => 'Sri Lakshmi Jewellers (Demo)', 'code' => 'demo', 'legal_name' => 'Sri Lakshmi Jewellers Pvt Ltd', 'gstin' => '33AABCS1234F1Z5',
                'pan' => 'AABCS1234F', 'address' => '12, Big Bazaar Street, Coimbatore', 'state_code' => '33', 'phone' => '0422-2345678', 'email' => 'accounts@example.com'],
            ['name' => 'Coimbatore Main', 'code' => 'CBE', 'invoice_prefix' => 'CBE', 'address' => '12, Big Bazaar Street', 'city' => 'Coimbatore', 'state' => 'Tamil Nadu',
                'state_code' => '33', 'pincode' => '641001', 'gstin' => '33AABCS1234F1Z5', 'phone' => '0422-2345678'],
            ['name' => 'Owner (Business Admin)', 'email' => 'admin@demo.local', 'password' => self::PASSWORD],
            ['plan_id' => $plan->id, 'starts_on' => now()->subMonth()->toDateString(), 'ends_on' => now()->addYear()->toDateString()],
        );

        $admin = User::where('email', 'admin@demo.local')->firstOrFail();
        $ctx->setTenant($tenant->id, $admin->id);
        $main = BusinessLocation::where('code', 'CBE')->firstOrFail();
        $branch = BusinessLocation::create(['name' => 'Tiruppur Branch', 'code' => 'TUP', 'invoice_prefix' => 'TUP', 'address' => '45, Kumaran Road', 'city' => 'Tiruppur',
            'state' => 'Tamil Nadu', 'state_code' => '33', 'pincode' => '641601', 'gstin' => '33AABCS1234F2Z4', 'is_active' => true]);
        $ctx->setLocation($branch->id, [$main->id, $branch->id]);
        $reg = new CashRegister();
        $reg->forceFill(['location_id' => $branch->id, 'name' => 'Counter 1', 'is_active' => true])->save();
        UserLocationAssignment::create(['user_id' => $admin->id, 'location_id' => $branch->id]);
        $admin->bumpPermissionsVersion();

        $roles = Role::pluck('id', 'name');
        $staff = [
            ['Branch Manager', 'manager@demo.local', 'Ravi (Branch Manager)', [$main->id]],
            ['Cashier', 'cashier@demo.local', 'Priya (Cashier)', [$main->id]],
            ['Sales Executive', 'sales@demo.local', 'Karthik (Sales)', [$main->id]],
            ['Inventory Manager', 'inventory@demo.local', 'Meena (Inventory)', [$main->id, $branch->id]],
            ['Purchase Manager', 'purchase@demo.local', 'Suresh (Purchase)', [$main->id]],
            ['Accountant', 'accounts@demo.local', 'Lakshmi (Accounts)', [$main->id, $branch->id]],
            ['Report Viewer', 'reports@demo.local', 'Auditor (Reports)', [$main->id]],
            ['Cashier', 'branch.cashier@demo.local', 'Arun (Branch Cashier)', [$branch->id]],
            ['Branch Manager', 'branch.manager@demo.local', 'Divya (Branch Manager)', [$branch->id]],
        ];
        foreach ($staff as [$role, $email, $name, $locs]) {
            $u = new User();
            $u->forceFill(['tenant_id' => $tenant->id, 'name' => $name, 'email' => $email, 'password' => self::PASSWORD, 'status' => 'active', 'default_location_id' => $locs[0]])->save();
            foreach ($locs as $l) {
                UserLocationAssignment::create(['user_id' => $u->id, 'location_id' => $l]);
            }
            UserRoleAssignment::create(['user_id' => $u->id, 'role_id' => $roles[$role], 'location_id' => null]);
        }

        // ---- rates for today (business-wide) + a branch-specific override
        $ctx->setLocation($main->id, [$main->id, $branch->id]);
        $p = fn (string $metal, string $label) => Purity::whereHas('metal', fn ($q) => $q->where('code', $metal))->where('label', $label)->firstOrFail();
        $rates = app(RateService::class);
        $rates->record([
            ['purity_id' => $p('gold', '24K')->id, 'rate_type' => 'sell', 'input_unit' => 'gram', 'input_value' => '7850'],
            ['purity_id' => $p('gold', '22K')->id, 'rate_type' => 'sell', 'input_unit' => 'gram', 'input_value' => '7200'],
            ['purity_id' => $p('gold', '18K')->id, 'rate_type' => 'sell', 'input_unit' => 'gram', 'input_value' => '5890'],
            ['purity_id' => $p('gold', '24K')->id, 'rate_type' => 'buy', 'input_unit' => 'gram', 'input_value' => '7650'],
            ['purity_id' => $p('silver', '999')->id, 'rate_type' => 'sell', 'input_unit' => 'kg', 'input_value' => '98000'],
            ['purity_id' => $p('silver', '999')->id, 'rate_type' => 'buy', 'input_unit' => 'kg', 'input_value' => '94000'],
            ['purity_id' => $p('silver', '925')->id, 'rate_type' => 'sell', 'input_unit' => 'gram', 'input_value' => '95'],
        ], null, now()->subMinutes(30)->toIso8601String(), 'Opening rates (demo)', $admin->id);
        $rates->record([['purity_id' => $p('gold', '22K')->id, 'rate_type' => 'sell', 'input_unit' => 'gram', 'input_value' => '7210']],
            $branch->id, now()->subMinutes(20)->toIso8601String(), 'Branch rate (demo)', $admin->id);

        // ---- parties
        $sup = Supplier::create(['name' => 'Chennai Bullion Traders', 'mobile' => '9840012345', 'gstin' => '33AAACC9876K1Z2', 'state_code' => '33', 'address' => 'NSC Bose Road, Chennai', 'is_active' => true]);
        Supplier::create(['name' => 'Mumbai Silver House', 'mobile' => '9820054321', 'gstin' => '27AAAFM4321L1Z9', 'state_code' => '27', 'address' => 'Zaveri Bazaar, Mumbai', 'is_active' => true]);
        foreach ([['Anitha R', '9876543210'], ['Murugan S', '9876501234'], ['Fathima B', '9789012345'], ['Ramesh Kumar', '9944556677']] as [$n, $m]) {
            Customer::create(['name' => $n, 'mobile' => $m, 'city' => 'Coimbatore', 'state_code' => '33', 'customer_type' => 'retail', 'credit_limit' => '50000']);
        }

        // ---- products
        $gold = Metal::where('code', 'gold')->first();
        $silver = Metal::where('code', 'silver')->first();
        $cat = fn (Metal $m, string $n) => Category::where('metal_id', $m->id)->whereNull('parent_id')->where('name', $n)->firstOrFail();
        $mk = fn (array $a) => Product::create($a + ['status' => 'active', 'hsn_code' => '7113', 'stone_charge' => '0', 'hallmark_charge' => '45']);
        $chain = $mk(['name' => '22K Gold Chain', 'sku' => 'GCHN-001', 'metal_id' => $gold->id, 'category_id' => $cat($gold, 'Chain')->id, 'purity_id' => $p('gold', '22K')->id,
            'stock_type' => 'tagged', 'va_type' => 'percent', 'va_value' => '12', 'making_type' => 'per_gram', 'making_value' => '350', 'reorder_qty' => 3]);
        $ring = $mk(['name' => '22K Ladies Ring', 'sku' => 'GRNG-001', 'metal_id' => $gold->id, 'category_id' => $cat($gold, 'Ring')->id, 'purity_id' => $p('gold', '22K')->id,
            'stock_type' => 'tagged', 'va_type' => 'percent', 'va_value' => '14', 'making_type' => 'fixed', 'making_value' => '500', 'reorder_qty' => 2]);
        $coin = $mk(['name' => '24K Gold Coin', 'sku' => 'GCOIN-24', 'barcode' => '8901000000011', 'metal_id' => $gold->id, 'category_id' => $cat($gold, 'Coin')->id,
            'purity_id' => $p('gold', '24K')->id, 'stock_type' => 'bulk', 'va_type' => 'none', 'va_value' => '0', 'making_type' => 'fixed', 'making_value' => '150', 'hsn_code' => '7108']);
        $loose = $mk(['name' => '22K Bulk Gold (Quick Sale)', 'sku' => 'G22-BULK', 'metal_id' => $gold->id, 'category_id' => $cat($gold, 'Other Jewellery')->id,
            'purity_id' => $p('gold', '22K')->id, 'stock_type' => 'bulk', 'va_type' => 'percent', 'va_value' => '10', 'making_type' => 'per_gram', 'making_value' => '300', 'reorder_weight' => '50']);
        $anklet = $mk(['name' => 'Silver Anklet (Kolusu)', 'sku' => 'SANK-001', 'metal_id' => $silver->id, 'category_id' => $cat($silver, 'Anklet')->id,
            'purity_id' => $p('silver', '925')->id, 'stock_type' => 'bulk', 'va_type' => 'percent', 'va_value' => '8', 'making_type' => 'per_gram', 'making_value' => '10', 'reorder_weight' => '200']);

        // ---- opening stock through a real purchase (exercises the full inward pipeline)
        $items = [];
        foreach ([['T22C1001', '10.250', '0'], ['T22C1002', '12.480', '0'], ['T22C1003', '8.115', '0']] as [$tag, $g, $s]) {
            $items[] = ['product_id' => $chain->id, 'tag_number' => $tag, 'gross_weight' => $g, 'stone_weight' => $s, 'rate' => '6950', 'making_amount' => '1500'];
        }
        foreach ([['T22R2001', '4.320', '0.150'], ['T22R2002', '3.875', '0']] as [$tag, $g, $s]) {
            $items[] = ['product_id' => $ring->id, 'tag_number' => $tag, 'gross_weight' => $g, 'stone_weight' => $s, 'rate' => '6950', 'making_amount' => '800', 'stone_charge' => '1200'];
        }
        $items[] = ['product_id' => $coin->id, 'quantity' => '10', 'gross_weight' => '80.000', 'rate' => '7600', 'making_amount' => '0'];
        $items[] = ['product_id' => $loose->id, 'quantity' => '1', 'gross_weight' => '250.000', 'rate' => '6950', 'making_amount' => '0'];
        $items[] = ['product_id' => $anklet->id, 'quantity' => '20', 'gross_weight' => '1000.000', 'rate' => '88', 'making_amount' => '0'];
        app(PurchaseService::class)->save([
            'supplier_id' => $sup->id, 'supplier_invoice_no' => 'CBT/2026/0001', 'supplier_invoice_date' => now()->toDateString(),
            'action' => 'finalize', 'items' => $items, 'notes' => 'Opening stock (demo)', 'other_expenses' => '500',
        ], $admin);

        $ctx->clear();
        $this->command?->info('Demo tenant ready. Users: admin@demo.local, manager@, cashier@, sales@, inventory@, purchase@, accounts@, reports@demo.local / '.self::PASSWORD);
    }
}
