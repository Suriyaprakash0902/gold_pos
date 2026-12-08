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
        Schema::create('product_tags', function (Blueprint $t) {
            $t->id();
            $t->tenantLocation();
            $t->unsignedBigInteger('product_id');
            $t->string('tag_number', 40);
            $t->string('barcode', 60)->nullable();
            $t->string('huid', 12)->nullable();
            $t->string('hallmark_details', 120)->nullable();
            $t->weight('gross_weight');
            $t->weight('stone_weight');
            $t->weight('other_weight');
            $t->weight('net_weight');
            $t->weight('fine_weight');
            $t->money('cost_amount');
            $t->string('va_type', 10)->nullable();
            $t->decimal('va_value', 12, 4)->nullable();
            $t->string('making_type', 20)->nullable();
            $t->decimal('making_value', 14, 4)->nullable();
            $t->money('stone_charge');
            $t->string('status', 20)->default('in_stock');
            $t->unsignedBigInteger('purchase_item_id')->nullable();
            $t->timestampTz('received_at')->useCurrent();
            $t->timestampTz('sold_at')->nullable();
            $t->timestampsTz();
            $t->unique(['tenant_id', 'tag_number']);
            $t->index(['tenant_id', 'location_id', 'status']);
            $t->index(['tenant_id', 'product_id', 'status']);
        });
        TS::tenantKey('product_tags');
        TS::tenantFk('product_tags', 'location_id', 'business_locations');
        TS::tenantFk('product_tags', 'product_id', 'products');
        TS::enum('product_tags', 'status', ['in_stock', 'reserved', 'sold', 'in_transit', 'pending_inspection', 'damaged', 'returned_to_supplier', 'written_off']);
        TS::check('product_tags', 'weights', 'gross_weight >= 0 AND stone_weight >= 0 AND other_weight >= 0 AND net_weight >= 0 AND fine_weight >= 0 AND net_weight = gross_weight - stone_weight - other_weight');
        DB::statement('CREATE UNIQUE INDEX product_tags_unique_barcode ON product_tags (tenant_id, barcode) WHERE barcode IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX product_tags_unique_huid ON product_tags (tenant_id, huid) WHERE huid IS NOT NULL');

        Schema::create('stock_pools', function (Blueprint $t) {
            $t->id();
            $t->tenantLocation();
            $t->unsignedBigInteger('product_id');
            $t->decimal('quantity', 14, 3)->default(0);
            $t->weight('gross_weight');
            $t->weight('net_weight');
            $t->weight('fine_weight');
            $t->money('cost_amount');
            $t->timestampsTz();
            $t->unique(['tenant_id', 'location_id', 'product_id']);
        });
        TS::tenantKey('stock_pools');
        TS::tenantFk('stock_pools', 'location_id', 'business_locations');
        TS::tenantFk('stock_pools', 'product_id', 'products');
        TS::check('stock_pools', 'non_negative', 'quantity >= 0 AND gross_weight >= 0 AND net_weight >= 0 AND fine_weight >= 0 AND cost_amount >= 0');

        // Read-optimised projection of available sellable stock per location & product (tagged + bulk).
        Schema::create('inventory_balances', function (Blueprint $t) {
            $t->id();
            $t->tenantLocation();
            $t->unsignedBigInteger('product_id');
            $t->unsignedBigInteger('metal_id');
            $t->unsignedBigInteger('purity_id');
            $t->unsignedBigInteger('category_id');
            $t->decimal('quantity', 14, 3)->default(0);
            $t->weight('gross_weight');
            $t->weight('net_weight');
            $t->weight('fine_weight');
            $t->money('cost_amount');
            $t->timestampsTz();
            $t->unique(['tenant_id', 'location_id', 'product_id']);
            $t->index(['tenant_id', 'location_id', 'metal_id', 'purity_id']);
        });
        TS::tenantFk('inventory_balances', 'location_id', 'business_locations');
        TS::tenantFk('inventory_balances', 'product_id', 'products');
        TS::check('inventory_balances', 'non_negative', 'quantity >= 0 AND gross_weight >= 0 AND net_weight >= 0 AND fine_weight >= 0');

        Schema::create('old_metal_batches', function (Blueprint $t) {
            $t->id();
            $t->tenantLocation();
            $t->string('batch_number', 40);
            $t->unsignedBigInteger('metal_id');
            $t->unsignedBigInteger('purity_id')->nullable();
            $t->string('source', 12); // exchange | purchase | return
            $t->unsignedBigInteger('exchange_item_id')->nullable();
            $t->string('description', 200)->nullable();
            $t->weight('gross_weight');
            $t->weight('net_weight');
            $t->weight('recoverable_weight');
            $t->decimal('tested_fineness', 7, 3);
            $t->weight('fine_weight');
            $t->money('cost_amount');
            $t->string('status', 20)->default('received');
            $t->weight('output_fine_weight')->nullable();
            $t->timestampsTz();
            $t->unique(['tenant_id', 'batch_number']);
            $t->index(['tenant_id', 'location_id', 'metal_id', 'status']);
        });
        TS::tenantKey('old_metal_batches');
        TS::tenantFk('old_metal_batches', 'location_id', 'business_locations');
        TS::tenantFk('old_metal_batches', 'metal_id', 'metals');
        TS::enum('old_metal_batches', 'status', ['received', 'pending_testing', 'tested', 'approved', 'sent_for_melting', 'refined', 'converted', 'sold', 'returned']);
        TS::enum('old_metal_batches', 'source', ['exchange', 'purchase', 'return']);

        Schema::create('metal_conversion_transactions', function (Blueprint $t) {
            $t->id();
            $t->tenantLocation();
            $t->unsignedBigInteger('old_metal_batch_id');
            $t->string('type', 12); // melting | refining | conversion | sale
            $t->string('from_status', 20);
            $t->string('to_status', 20);
            $t->weight('input_fine_weight');
            $t->weight('output_fine_weight');
            $t->weight('loss_weight');
            $t->text('notes')->nullable();
            $t->foreignId('created_by')->constrained('users');
            $t->timestampTz('created_at')->useCurrent();
        });
        TS::tenantFk('metal_conversion_transactions', 'old_metal_batch_id', 'old_metal_batches');

        // Immutable stock ledger. Quantities/weights are signed (+ inward, − outward).
        Schema::create('inventory_movements', function (Blueprint $t) {
            $t->id();
            $t->tenantLocation();
            $t->unsignedBigInteger('product_id')->nullable();
            $t->unsignedBigInteger('product_tag_id')->nullable();
            $t->unsignedBigInteger('stock_pool_id')->nullable();
            $t->unsignedBigInteger('old_metal_batch_id')->nullable();
            $t->unsignedBigInteger('metal_id');
            $t->unsignedBigInteger('purity_id')->nullable();
            $t->string('movement_type', 24);
            $t->string('stock_bucket', 12)->default('available'); // available | in_transit | old_metal | damaged | inspection
            $t->decimal('quantity', 14, 3);
            $t->decimal('gross_weight', 18, 3);
            $t->decimal('net_weight', 18, 3);
            $t->decimal('fine_weight', 18, 3);
            $t->decimal('cost_amount', 20, 2);
            $t->string('reference_type', 40)->nullable();
            $t->unsignedBigInteger('reference_id')->nullable();
            $t->unsignedBigInteger('reversal_of_id')->nullable();
            $t->text('notes')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users');
            $t->timestampTz('created_at')->useCurrent();
            $t->index(['tenant_id', 'location_id', 'created_at']);
            $t->index(['tenant_id', 'product_id', 'created_at']);
            $t->index(['reference_type', 'reference_id']);
        });
        TS::tenantFk('inventory_movements', 'location_id', 'business_locations');
        TS::enum('inventory_movements', 'movement_type', ['opening', 'purchase_in', 'sale_out', 'sale_return', 'purchase_return',
            'exchange_in', 'transfer_out', 'transfer_in', 'adjustment_in', 'adjustment_out', 'damage', 'melting', 'refining', 'conversion', 'inspection_release']);
        DB::unprepared('CREATE TRIGGER inventory_movements_immutable BEFORE UPDATE OR DELETE ON inventory_movements FOR EACH ROW EXECUTE FUNCTION forbid_mutation();');

        Schema::create('stock_transfers', function (Blueprint $t) {
            $t->id();
            $t->tenant();
            $t->string('transfer_number', 40);
            $t->unsignedBigInteger('from_location_id');
            $t->unsignedBigInteger('to_location_id');
            $t->string('status', 20)->default('draft');
            $t->text('notes')->nullable();
            $t->foreignId('created_by')->constrained('users');
            $t->foreignId('requested_by')->nullable()->constrained('users');
            $t->timestampTz('requested_at')->nullable();
            $t->foreignId('approved_by')->nullable()->constrained('users');
            $t->timestampTz('approved_at')->nullable();
            $t->foreignId('dispatched_by')->nullable()->constrained('users');
            $t->timestampTz('dispatched_at')->nullable();
            $t->foreignId('received_by')->nullable()->constrained('users');
            $t->timestampTz('received_at')->nullable();
            $t->foreignId('rejected_by')->nullable()->constrained('users');
            $t->timestampTz('rejected_at')->nullable();
            $t->text('rejection_reason')->nullable();
            $t->foreignId('cancelled_by')->nullable()->constrained('users');
            $t->timestampTz('cancelled_at')->nullable();
            $t->timestampsTz();
            $t->unique(['tenant_id', 'transfer_number']);
            $t->index(['tenant_id', 'from_location_id', 'status']);
            $t->index(['tenant_id', 'to_location_id', 'status']);
        });
        TS::tenantKey('stock_transfers');
        TS::tenantFk('stock_transfers', 'from_location_id', 'business_locations');
        TS::tenantFk('stock_transfers', 'to_location_id', 'business_locations');
        TS::check('stock_transfers', 'different', 'from_location_id <> to_location_id');
        TS::enum('stock_transfers', 'status', ['draft', 'requested', 'approved', 'in_transit', 'received', 'completed', 'rejected', 'cancelled']);

        Schema::create('stock_transfer_items', function (Blueprint $t) {
            $t->id();
            $t->tenant();
            $t->unsignedBigInteger('stock_transfer_id');
            $t->unsignedBigInteger('product_id');
            $t->unsignedBigInteger('product_tag_id')->nullable();
            $t->decimal('quantity', 14, 3);
            $t->weight('gross_weight');
            $t->weight('net_weight');
            $t->weight('fine_weight');
            $t->money('cost_amount');
        });
        TS::tenantFk('stock_transfer_items', 'stock_transfer_id', 'stock_transfers', 'CASCADE');
        TS::tenantFk('stock_transfer_items', 'product_id', 'products');
        TS::tenantFk('stock_transfer_items', 'product_tag_id', 'product_tags');
        TS::check('stock_transfer_items', 'positive', 'quantity > 0 AND gross_weight >= 0');

        Schema::create('stock_adjustments', function (Blueprint $t) {
            $t->id();
            $t->tenantLocation();
            $t->string('adjustment_number', 40);
            $t->string('adjustment_type', 12); // gain | loss | damage | opening
            $t->string('status', 12)->default('pending');
            $t->text('reason');
            $t->foreignId('requested_by')->constrained('users');
            $t->foreignId('approved_by')->nullable()->constrained('users');
            $t->timestampTz('approved_at')->nullable();
            $t->text('decision_note')->nullable();
            $t->unsignedBigInteger('stock_count_id')->nullable();
            $t->timestampsTz();
            $t->unique(['tenant_id', 'adjustment_number']);
        });
        TS::tenantKey('stock_adjustments');
        TS::tenantFk('stock_adjustments', 'location_id', 'business_locations');
        TS::enum('stock_adjustments', 'status', ['pending', 'approved', 'rejected', 'cancelled']);
        TS::enum('stock_adjustments', 'adjustment_type', ['gain', 'loss', 'damage', 'opening']);

        Schema::create('stock_adjustment_items', function (Blueprint $t) {
            $t->id();
            $t->tenant();
            $t->unsignedBigInteger('stock_adjustment_id');
            $t->unsignedBigInteger('product_id');
            $t->unsignedBigInteger('product_tag_id')->nullable();
            $t->decimal('quantity', 14, 3);
            $t->weight('gross_weight');
            $t->weight('net_weight');
            $t->weight('fine_weight');
            $t->money('cost_amount');
        });
        TS::tenantFk('stock_adjustment_items', 'stock_adjustment_id', 'stock_adjustments', 'CASCADE');
        TS::tenantFk('stock_adjustment_items', 'product_id', 'products');
        TS::tenantFk('stock_adjustment_items', 'product_tag_id', 'product_tags');

        Schema::create('stock_counts', function (Blueprint $t) {
            $t->id();
            $t->tenantLocation();
            $t->string('count_number', 40);
            $t->string('status', 12)->default('open');
            $t->text('notes')->nullable();
            $t->foreignId('created_by')->constrained('users');
            $t->foreignId('submitted_by')->nullable()->constrained('users');
            $t->timestampTz('submitted_at')->nullable();
            $t->foreignId('approved_by')->nullable()->constrained('users');
            $t->timestampTz('approved_at')->nullable();
            $t->timestampsTz();
            $t->unique(['tenant_id', 'count_number']);
        });
        TS::tenantKey('stock_counts');
        TS::tenantFk('stock_counts', 'location_id', 'business_locations');
        TS::enum('stock_counts', 'status', ['open', 'submitted', 'approved', 'rejected']);

        Schema::create('stock_count_items', function (Blueprint $t) {
            $t->id();
            $t->tenant();
            $t->unsignedBigInteger('stock_count_id');
            $t->unsignedBigInteger('product_id');
            $t->decimal('system_quantity', 14, 3)->default(0);
            $t->weight('system_net_weight');
            $t->decimal('counted_quantity', 14, 3)->nullable();
            $t->weight('counted_net_weight')->nullable();
            $t->jsonb('scanned_tags')->default('[]');
            $t->unique(['stock_count_id', 'product_id']);
        });
        TS::tenantFk('stock_count_items', 'stock_count_id', 'stock_counts', 'CASCADE');
        TS::tenantFk('stock_count_items', 'product_id', 'products');
    }

    public function down(): void
    {
        foreach (['stock_count_items', 'stock_counts', 'stock_adjustment_items', 'stock_adjustments', 'stock_transfer_items',
            'stock_transfers', 'inventory_movements', 'metal_conversion_transactions', 'old_metal_batches',
            'inventory_balances', 'stock_pools', 'product_tags'] as $tbl) {
            Schema::dropIfExists($tbl);
        }
    }
};
