<?php

use App\Services\Access\AccessService;
use App\Services\Platform\TenantProvisioner;
use App\Support\Database\TenantSchema as TS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Chit / jewellery savings schemes.
 *   chit_schemes       – plan templates (tenant-wide)
 *   chit_enrollments   – a customer's membership in a plan (owned by the enrolling location)
 *   chit_installments  – each monthly instalment received
 * Instalments are a liability (2150 Chit Scheme Deposits) until redeemed against a sale or refunded.
 */
return new class extends Migration
{
    private const TABLES = ['chit_schemes', 'chit_enrollments', 'chit_installments'];

    public function up(): void
    {
        Schema::create('chit_schemes', function (Blueprint $t) {
            $t->id();
            $t->tenant();
            $t->string('code', 30);
            $t->string('name', 120);
            $t->string('scheme_type', 10)->default('amount'); // amount | weight
            $t->money('installment_amount');
            $t->unsignedSmallInteger('duration_months');
            $t->string('bonus_type', 14)->default('none'); // none | installments | fixed | percent
            $t->decimal('bonus_value', 14, 3)->default(0);
            $t->unsignedBigInteger('purity_id')->nullable(); // weight schemes accumulate this purity
            $t->boolean('allow_early_redemption')->default(false);
            $t->text('description')->nullable();
            $t->text('terms')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestampsTz();
            $t->unique(['tenant_id', 'code']);
        });
        TS::tenantKey('chit_schemes');
        TS::tenantFk('chit_schemes', 'purity_id', 'purities');
        TS::enum('chit_schemes', 'scheme_type', ['amount', 'weight']);
        TS::enum('chit_schemes', 'bonus_type', ['none', 'installments', 'fixed', 'percent']);
        TS::check('chit_schemes', 'values', 'installment_amount > 0 AND duration_months BETWEEN 1 AND 120 AND bonus_value >= 0');
        TS::check('chit_schemes', 'weight_purity', "scheme_type <> 'weight' OR purity_id IS NOT NULL");

        Schema::create('chit_enrollments', function (Blueprint $t) {
            $t->id();
            $t->tenantLocation();
            $t->string('enrollment_number', 40);
            $t->unsignedBigInteger('chit_scheme_id');
            $t->unsignedBigInteger('customer_id');
            // Plan terms are copied so later plan edits never change a running membership.
            $t->string('scheme_type', 10);
            $t->money('installment_amount');
            $t->unsignedSmallInteger('duration_months');
            $t->string('bonus_type', 14);
            $t->decimal('bonus_value', 14, 3)->default(0);
            $t->unsignedBigInteger('purity_id')->nullable();
            $t->boolean('allow_early_redemption')->default(false);
            $t->date('start_date');
            $t->date('maturity_date');
            $t->string('status', 12)->default('active'); // active | matured | redeemed | closed | cancelled
            $t->unsignedSmallInteger('installments_paid')->default(0);
            $t->money('total_paid');
            $t->weight('total_weight');
            $t->money('bonus_amount');
            $t->money('redeemed_value');
            $t->money('redeemed_applied');
            $t->money('redeemed_to_advance');
            $t->unsignedBigInteger('redeemed_sale_id')->nullable();
            $t->timestampTz('redeemed_at')->nullable();
            $t->money('refund_amount');
            $t->money('closure_charge');
            $t->timestampTz('closed_at')->nullable();
            $t->text('close_reason')->nullable();
            $t->string('nominee', 120)->nullable();
            $t->text('notes')->nullable();
            $t->foreignId('created_by')->constrained('users');
            $t->timestampsTz();
            $t->unique(['tenant_id', 'enrollment_number']);
            $t->index(['tenant_id', 'customer_id', 'status']);
            $t->index(['tenant_id', 'location_id', 'status']);
        });
        TS::tenantKey('chit_enrollments');
        TS::tenantFk('chit_enrollments', 'location_id', 'business_locations');
        TS::tenantFk('chit_enrollments', 'chit_scheme_id', 'chit_schemes');
        TS::tenantFk('chit_enrollments', 'customer_id', 'customers');
        TS::tenantFk('chit_enrollments', 'purity_id', 'purities');
        TS::tenantFk('chit_enrollments', 'redeemed_sale_id', 'sales');
        TS::enum('chit_enrollments', 'status', ['active', 'matured', 'redeemed', 'closed', 'cancelled']);
        TS::check('chit_enrollments', 'amounts', 'total_paid >= 0 AND total_weight >= 0 AND installments_paid <= duration_months AND redeemed_applied >= 0 AND redeemed_to_advance >= 0 AND refund_amount >= 0 AND closure_charge >= 0');

        Schema::create('chit_installments', function (Blueprint $t) {
            $t->id();
            $t->tenantLocation();
            $t->unsignedBigInteger('chit_enrollment_id');
            $t->unsignedSmallInteger('installment_no');
            $t->money('amount');
            $t->decimal('rate_per_gram', 20, 6)->nullable();
            $t->weight('weight');
            $t->string('receipt_number', 40);
            $t->unsignedBigInteger('payment_id')->nullable();
            $t->string('status', 10)->default('paid'); // paid | reversed
            $t->timestampTz('paid_at');
            $t->foreignId('created_by')->constrained('users');
            $t->timestampsTz();
            $t->index(['tenant_id', 'chit_enrollment_id']);
            $t->index(['tenant_id', 'location_id', 'paid_at']);
        });
        TS::tenantFk('chit_installments', 'location_id', 'business_locations');
        TS::tenantFk('chit_installments', 'chit_enrollment_id', 'chit_enrollments', 'CASCADE');
        TS::enum('chit_installments', 'status', ['paid', 'reversed']);
        TS::check('chit_installments', 'amounts', 'amount > 0 AND weight >= 0');
        DB::statement("CREATE UNIQUE INDEX chit_installments_unique_no ON chit_installments (chit_enrollment_id, installment_no) WHERE status = 'paid'");

        // Sales: amount settled from a matured chit.
        Schema::table('sales', function (Blueprint $t) {
            $t->decimal('chit_applied', 20, 2)->default(0)->after('advance_applied');
        });
        TS::check('sales', 'chit_applied', 'chit_applied >= 0');

        // Payments: new purpose for instalment receipts.
        DB::statement('ALTER TABLE payments DROP CONSTRAINT IF EXISTS payments_purpose_chk');
        TS::enum('payments', 'purpose', ['sale', 'purchase', 'receipt', 'refund', 'advance', 'payout', 'expense', 'supplier_advance', 'chit']);

        // Row-level security, same policy as every tenant table.
        $role = config('database.connections.pgsql.username');
        $cond = "(current_setting('app.platform', true) = 'on' OR tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::bigint)";
        foreach (self::TABLES as $table) {
            DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
            DB::statement("CREATE POLICY tenant_isolation ON {$table} USING {$cond} WITH CHECK {$cond}");
            DB::statement("GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE {$table} TO {$role}");
            DB::statement("GRANT USAGE, SELECT ON SEQUENCE {$table}_id_seq TO {$role}");
        }

        // New permissions, granted to the matching default roles of every existing business.
        TenantProvisioner::syncPermissions();
        $grants = [
            'Business Admin' => AccessService::expand(['chit.*']),
            'Branch Manager' => AccessService::expand(['chit.*']),
            'Cashier' => ['chit.view', 'chit.enroll', 'chit.collect'],
            'Sales Executive' => ['chit.view', 'chit.enroll'],
            'Accountant' => ['chit.view', 'chit.collect'],
        ];
        $permIds = DB::table('permissions')->pluck('id', 'key');
        foreach ($grants as $roleName => $keys) {
            foreach (DB::table('roles')->where('name', $roleName)->get(['id', 'tenant_id']) as $r) {
                foreach ($keys as $k) {
                    if (isset($permIds[$k])) {
                        DB::table('role_permissions')->insertOrIgnore(['tenant_id' => $r->tenant_id, 'role_id' => $r->id, 'permission_id' => $permIds[$k]]);
                    }
                }
            }
        }
        // Cached permission sets are keyed by version: bump so users see the new menu immediately.
        DB::table('users')->whereNotNull('tenant_id')->increment('permissions_version');
    }

    public function down(): void
    {
        Schema::dropIfExists('chit_installments');
        Schema::dropIfExists('chit_enrollments');
        Schema::dropIfExists('chit_schemes');
        DB::statement('ALTER TABLE sales DROP CONSTRAINT IF EXISTS sales_chit_applied_chk');
        Schema::table('sales', fn (Blueprint $t) => $t->dropColumn('chit_applied'));
        DB::statement('ALTER TABLE payments DROP CONSTRAINT IF EXISTS payments_purpose_chk');
        TS::enum('payments', 'purpose', ['sale', 'purchase', 'receipt', 'refund', 'advance', 'payout', 'expense', 'supplier_advance']);
        DB::table('permissions')->where('module', 'chit')->delete();
    }
};
