<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Row-Level Security: second isolation layer under the Eloquent tenant scopes.
 *
 * The runtime role (gold_app) is NOSUPERUSER/NOBYPASSRLS and does not own the tables, and FORCE is set,
 * so policies always apply. Context comes from session variables set per request/job by TenantContext:
 *   app.tenant_id – current tenant
 *   app.platform  – 'on' only inside authenticated super-admin platform routes
 */
return new class extends Migration
{
    public const TENANT_TABLES = [
        'subscriptions', 'business_locations', 'user_location_assignments', 'roles', 'role_permissions',
        'user_role_assignments', 'permission_change_logs', 'idempotency_keys', 'notifications', 'approval_requests',
        'invoice_sequences', 'metals', 'purities', 'categories', 'tax_rates', 'customers', 'suppliers', 'products',
        'metal_rates', 'product_tags', 'stock_pools', 'inventory_balances', 'old_metal_batches',
        'metal_conversion_transactions', 'inventory_movements', 'stock_transfers', 'stock_transfer_items',
        'stock_adjustments', 'stock_adjustment_items', 'stock_counts', 'stock_count_items', 'purchases',
        'purchase_items', 'purchase_returns', 'purchase_return_items', 'sales', 'sale_items', 'sale_returns',
        'sale_return_items', 'exchange_transactions', 'exchange_items', 'cash_registers', 'cash_register_sessions',
        'cash_register_movements', 'payments', 'payment_allocations', 'customer_ledger', 'supplier_ledger',
        'accounts', 'journal_entries', 'journal_entry_lines', 'expense_categories', 'expenses', 'export_jobs',
        // nullable tenant_id: platform-level rows are visible only to platform context
        'audit_logs', 'login_activities', 'support_sessions',
    ];

    public function up(): void
    {
        $role = config('database.connections.pgsql.username');
        $cond = "(current_setting('app.platform', true) = 'on' OR tenant_id = NULLIF(current_setting('app.tenant_id', true), '')::bigint)";

        foreach (self::TENANT_TABLES as $table) {
            DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
            DB::statement("DROP POLICY IF EXISTS tenant_isolation ON {$table}");
            DB::statement("CREATE POLICY tenant_isolation ON {$table} USING {$cond} WITH CHECK {$cond}");
        }

        // Runtime role privileges (default privileges cover future tables; this covers existing ones).
        DB::statement("GRANT USAGE ON SCHEMA public TO {$role}");
        DB::statement("GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO {$role}");
        DB::statement("GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO {$role}");
        DB::statement("REVOKE ALL ON TABLE migrations FROM {$role}");
        // Append-only tables: runtime role may only insert/select.
        foreach (['audit_logs', 'inventory_movements', 'customer_ledger', 'supplier_ledger', 'journal_entry_lines', 'cash_register_movements', 'metal_rates'] as $t) {
            DB::statement("REVOKE UPDATE, DELETE ON TABLE {$t} FROM {$role}");
        }
    }

    public function down(): void
    {
        foreach (self::TENANT_TABLES as $table) {
            DB::statement("DROP POLICY IF EXISTS tenant_isolation ON {$table}");
            DB::statement("ALTER TABLE {$table} NO FORCE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$table} DISABLE ROW LEVEL SECURITY");
        }
    }
};
