<?php

use App\Support\Database\TenantSchema as TS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('metals', function (Blueprint $t) {
            $t->id();
            $t->tenant();
            $t->string('code', 20);
            $t->string('name', 60);
            $t->boolean('is_active')->default(true);
            $t->unsignedSmallInteger('sort')->default(0);
            $t->timestampsTz();
            $t->unique(['tenant_id', 'code']);
        });
        TS::tenantKey('metals');

        Schema::create('purities', function (Blueprint $t) {
            $t->id();
            $t->tenant();
            $t->unsignedBigInteger('metal_id');
            $t->string('label', 20);
            $t->decimal('karat', 5, 2)->nullable();
            $t->decimal('fineness', 7, 3);           // parts per thousand
            $t->decimal('conversion_factor', 12, 8);  // fineness / 1000
            $t->boolean('is_reference')->default(false);
            $t->boolean('is_active')->default(true);
            $t->unsignedSmallInteger('sort')->default(0);
            $t->timestampsTz();
            $t->unique(['tenant_id', 'metal_id', 'label']);
        });
        TS::tenantKey('purities');
        TS::tenantFk('purities', 'metal_id', 'metals');
        TS::check('purities', 'fineness', 'fineness > 0 AND fineness <= 1000');
        DB::statement('CREATE UNIQUE INDEX purities_one_reference ON purities (tenant_id, metal_id) WHERE is_reference');

        Schema::create('categories', function (Blueprint $t) {
            $t->id();
            $t->tenant();
            $t->unsignedBigInteger('metal_id');
            $t->unsignedBigInteger('parent_id')->nullable();
            $t->string('name', 80);
            $t->string('code', 20)->nullable();
            $t->string('default_hsn', 10)->default('7113');
            $t->boolean('is_active')->default(true);
            $t->unsignedSmallInteger('sort')->default(0);
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        TS::tenantKey('categories');
        TS::tenantFk('categories', 'metal_id', 'metals');
        TS::tenantFk('categories', 'parent_id', 'categories');
        DB::statement('CREATE UNIQUE INDEX categories_unique_name ON categories (tenant_id, metal_id, COALESCE(parent_id, 0), lower(name)) WHERE deleted_at IS NULL');

        Schema::create('tax_rates', function (Blueprint $t) {
            $t->id();
            $t->tenant();
            $t->string('name', 80);
            $t->string('hsn_code', 10);
            $t->decimal('rate', 6, 3);
            $t->string('applies_to', 12)->default('goods');
            $t->boolean('is_default')->default(false);
            $t->boolean('is_active')->default(true);
            $t->timestampsTz();
            $t->unique(['tenant_id', 'hsn_code', 'applies_to']);
        });
        TS::tenantKey('tax_rates');
        TS::check('tax_rates', 'rate', 'rate >= 0 AND rate <= 100');
        TS::enum('tax_rates', 'applies_to', ['goods', 'service', 'job_work']);

        Schema::create('customers', function (Blueprint $t) {
            $t->id();
            $t->tenant();
            $t->string('code', 20)->nullable();
            $t->string('name', 160);
            $t->string('mobile', 15)->nullable();
            $t->string('email', 160)->nullable();
            $t->text('address')->nullable();
            $t->string('city', 80)->nullable();
            $t->string('state_code', 2)->nullable();
            $t->string('gstin', 15)->nullable();
            $t->string('pan', 10)->nullable();
            $t->string('id_proof_type', 30)->nullable();
            $t->string('id_proof_number', 40)->nullable();
            $t->string('customer_type', 20)->default('retail');
            $t->money('opening_balance');
            $t->money('credit_limit');
            $t->money('balance');           // +ve = customer owes business
            $t->money('advance_balance');   // advances / credit notes held for the customer
            $t->integer('loyalty_points')->default(0);
            $t->boolean('is_walk_in')->default(false);
            $t->text('notes')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
            $t->index(['tenant_id', 'name']);
        });
        TS::tenantKey('customers');
        DB::statement('CREATE UNIQUE INDEX customers_unique_mobile ON customers (tenant_id, mobile) WHERE mobile IS NOT NULL AND deleted_at IS NULL');
        DB::statement('CREATE UNIQUE INDEX customers_one_walk_in ON customers (tenant_id) WHERE is_walk_in');
        DB::statement('CREATE INDEX customers_name_trgm ON customers USING gin (name gin_trgm_ops)');
        TS::check('customers', 'advance', 'advance_balance >= 0');
        TS::enum('customers', 'customer_type', ['retail', 'wholesale', 'business']);

        Schema::create('suppliers', function (Blueprint $t) {
            $t->id();
            $t->tenant();
            $t->string('code', 20)->nullable();
            $t->string('name', 160);
            $t->string('contact_person', 120)->nullable();
            $t->string('mobile', 15)->nullable();
            $t->string('email', 160)->nullable();
            $t->text('address')->nullable();
            $t->string('state_code', 2)->nullable();
            $t->string('gstin', 15)->nullable();
            $t->string('pan', 10)->nullable();
            $t->money('opening_balance');
            $t->money('balance');          // +ve = business owes supplier
            $t->money('advance_balance');  // advances paid to supplier
            $t->text('notes')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestampsTz();
            $t->softDeletesTz();
            $t->index(['tenant_id', 'name']);
        });
        TS::tenantKey('suppliers');
        DB::statement('CREATE UNIQUE INDEX suppliers_unique_gstin ON suppliers (tenant_id, gstin) WHERE gstin IS NOT NULL AND deleted_at IS NULL');

        Schema::create('products', function (Blueprint $t) {
            $t->id();
            $t->tenant();
            $t->string('name', 160);
            $t->string('sku', 40);
            $t->string('barcode', 60)->nullable();
            $t->unsignedBigInteger('metal_id');
            $t->unsignedBigInteger('category_id');
            $t->unsignedBigInteger('subcategory_id')->nullable();
            $t->unsignedBigInteger('purity_id');
            $t->unsignedBigInteger('tax_rate_id')->nullable();
            $t->unsignedBigInteger('supplier_id')->nullable();
            $t->string('hsn_code', 10)->default('7113');
            $t->string('stock_type', 10); // tagged | bulk
            $t->string('va_type', 10)->default('percent');
            $t->decimal('va_value', 12, 4)->default(0);
            $t->string('making_type', 20)->default('per_gram');
            $t->decimal('making_value', 14, 4)->default(0);
            $t->money('stone_charge');
            $t->money('hallmark_charge');
            $t->boolean('hallmark_required')->default(false);
            $t->weight('reorder_weight');
            $t->unsignedInteger('reorder_qty')->default(0);
            $t->text('description')->nullable();
            $t->string('image_path')->nullable();
            $t->string('status', 12)->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
            $t->unique(['tenant_id', 'sku']);
            $t->index(['tenant_id', 'metal_id', 'category_id', 'purity_id']);
        });
        TS::tenantKey('products');
        TS::tenantFk('products', 'metal_id', 'metals');
        TS::tenantFk('products', 'category_id', 'categories');
        TS::tenantFk('products', 'subcategory_id', 'categories');
        TS::tenantFk('products', 'purity_id', 'purities');
        TS::tenantFk('products', 'tax_rate_id', 'tax_rates');
        TS::tenantFk('products', 'supplier_id', 'suppliers');
        TS::enum('products', 'stock_type', ['tagged', 'bulk']);
        TS::enum('products', 'va_type', ['none', 'percent', 'grams', 'fixed']);
        TS::enum('products', 'making_type', ['none', 'fixed', 'per_gram', 'percent_metal', 'percent_metal_va']);
        TS::enum('products', 'status', ['active', 'inactive']);
        DB::statement('CREATE UNIQUE INDEX products_unique_barcode ON products (tenant_id, barcode) WHERE barcode IS NOT NULL AND deleted_at IS NULL');
        DB::statement('CREATE INDEX products_name_trgm ON products USING gin (name gin_trgm_ops)');

        Schema::create('metal_rates', function (Blueprint $t) {
            $t->id();
            $t->tenant();
            $t->unsignedBigInteger('location_id')->nullable(); // NULL = business-wide
            $t->unsignedBigInteger('metal_id');
            $t->unsignedBigInteger('purity_id');
            $t->string('rate_type', 8);  // sell | buy
            $t->rate('rate_per_gram');
            $t->string('input_unit', 8)->default('gram'); // gram | 10g | kg
            $t->rate('input_value');
            $t->string('source', 12)->default('manual');  // manual | derived | override | provider
            $t->unsignedBigInteger('reference_rate_id')->nullable();
            $t->timestampTz('effective_from');
            $t->foreignId('created_by')->nullable()->constrained('users');
            $t->text('remarks')->nullable();
            $t->timestampTz('created_at')->useCurrent();
            $t->index(['tenant_id', 'purity_id', 'rate_type', 'location_id', 'effective_from'], 'metal_rates_lookup');
        });
        TS::tenantKey('metal_rates');
        TS::tenantFk('metal_rates', 'location_id', 'business_locations');
        TS::tenantFk('metal_rates', 'metal_id', 'metals');
        TS::tenantFk('metal_rates', 'purity_id', 'purities');
        TS::enum('metal_rates', 'rate_type', ['sell', 'buy']);
        TS::enum('metal_rates', 'input_unit', ['gram', '10g', 'kg']);
        TS::enum('metal_rates', 'source', ['manual', 'derived', 'override', 'provider']);
        TS::check('metal_rates', 'positive', 'rate_per_gram > 0');
        // Rates are versioned records: history is immutable.
        DB::unprepared('CREATE TRIGGER metal_rates_immutable BEFORE UPDATE OR DELETE ON metal_rates FOR EACH ROW EXECUTE FUNCTION forbid_mutation();');
    }

    public function down(): void
    {
        foreach (['metal_rates', 'products', 'suppliers', 'customers', 'tax_rates', 'categories', 'purities', 'metals'] as $tbl) {
            Schema::dropIfExists($tbl);
        }
    }
};
