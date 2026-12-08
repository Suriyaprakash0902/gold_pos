<?php

use App\Support\Database\TenantSchema as TS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private function weights(Blueprint $t): void
    {
        $t->decimal('quantity', 14, 3)->default(1);
        $t->weight('gross_weight');
        $t->weight('stone_weight');
        $t->weight('other_weight');
        $t->weight('net_weight');
        $t->weight('fine_weight');
    }

    private function taxCols(Blueprint $t): void
    {
        $t->money('taxable_amount');
        $t->decimal('tax_rate', 6, 3)->default(0);
        $t->money('cgst_amount');
        $t->money('sgst_amount');
        $t->money('igst_amount');
        $t->money('tax_amount');
    }

    public function up(): void
    {
        // ------------------------------------------------------------------ Purchases
        Schema::create('purchases', function (Blueprint $t) {
            $t->id();
            $t->tenantLocation();
            $t->string('purchase_number', 40)->nullable();
            $t->unsignedBigInteger('supplier_id');
            $t->string('supplier_invoice_no', 60)->nullable();
            $t->date('supplier_invoice_date')->nullable();
            $t->string('status', 16)->default('draft');
            $t->boolean('intra_state')->default(true);
            $t->money('metal_value');
            $t->money('making_amount');
            $t->money('other_expenses');
            $this->taxCols($t);
            $t->money('round_off');
            $t->money('total_amount');
            $t->money('paid_amount');
            $t->money('balance_amount');
            $t->money('returned_amount');
            $t->string('attachment_path')->nullable();
            $t->text('notes')->nullable();
            $t->date('purchase_date');
            $t->foreignId('created_by')->constrained('users');
            $t->foreignId('approved_by')->nullable()->constrained('users');
            $t->timestampTz('finalized_at')->nullable();
            $t->timestampsTz();
            $t->index(['tenant_id', 'location_id', 'purchase_date']);
            $t->index(['tenant_id', 'supplier_id']);
        });
        TS::tenantKey('purchases');
        TS::tenantFk('purchases', 'location_id', 'business_locations');
        TS::tenantFk('purchases', 'supplier_id', 'suppliers');
        TS::enum('purchases', 'status', ['draft', 'ordered', 'pending_approval', 'finalized', 'cancelled']);
        DB::statement("CREATE UNIQUE INDEX purchases_unique_supplier_invoice ON purchases (tenant_id, supplier_id, lower(supplier_invoice_no)) WHERE supplier_invoice_no IS NOT NULL AND status <> 'cancelled'");
        DB::statement('CREATE UNIQUE INDEX purchases_unique_number ON purchases (tenant_id, purchase_number) WHERE purchase_number IS NOT NULL');

        Schema::create('purchase_items', function (Blueprint $t) {
            $t->id();
            $t->tenant();
            $t->unsignedBigInteger('purchase_id');
            $t->unsignedBigInteger('product_id');
            $t->unsignedBigInteger('metal_id');
            $t->unsignedBigInteger('purity_id');
            $t->string('tag_number', 40)->nullable();
            $t->string('huid', 12)->nullable();
            $this->weights($t);
            $t->string('rate_basis', 8)->default('purity');
            $t->rate('rate');
            $t->weight('va_weight');
            $t->money('va_amount');
            $t->money('metal_value');
            $t->money('making_amount');
            $t->money('stone_charge');
            $this->taxCols($t);
            $t->money('line_total');
            $t->money('cost_amount'); // taxable + allocated expenses (input GST excluded)
            $t->unsignedBigInteger('product_tag_id')->nullable();
            $t->decimal('returned_quantity', 14, 3)->default(0);
            $t->weight('returned_net_weight');
        });
        TS::tenantKey('purchase_items');
        TS::tenantFk('purchase_items', 'purchase_id', 'purchases', 'CASCADE');
        TS::tenantFk('purchase_items', 'product_id', 'products');
        TS::check('purchase_items', 'weights', 'net_weight = gross_weight - stone_weight - other_weight AND net_weight >= 0 AND quantity > 0');
        TS::check('purchase_items', 'returned', 'returned_quantity <= quantity AND returned_net_weight <= net_weight');

        Schema::create('purchase_returns', function (Blueprint $t) {
            $t->id();
            $t->tenantLocation();
            $t->string('return_number', 40);
            $t->unsignedBigInteger('purchase_id');
            $t->unsignedBigInteger('supplier_id');
            $t->text('reason');
            $this->taxCols($t);
            $t->money('total_amount');
            $t->money('cost_amount');
            $t->foreignId('created_by')->constrained('users');
            $t->timestampsTz();
            $t->unique(['tenant_id', 'return_number']);
        });
        TS::tenantKey('purchase_returns');
        TS::tenantFk('purchase_returns', 'purchase_id', 'purchases');
        TS::tenantFk('purchase_returns', 'supplier_id', 'suppliers');

        Schema::create('purchase_return_items', function (Blueprint $t) {
            $t->id();
            $t->tenant();
            $t->unsignedBigInteger('purchase_return_id');
            $t->unsignedBigInteger('purchase_item_id');
            $t->decimal('quantity', 14, 3);
            $t->weight('gross_weight');
            $t->weight('net_weight');
            $t->weight('fine_weight');
            $this->taxCols($t);
            $t->money('total_amount');
            $t->money('cost_amount');
        });
        TS::tenantFk('purchase_return_items', 'purchase_return_id', 'purchase_returns', 'CASCADE');
        TS::tenantFk('purchase_return_items', 'purchase_item_id', 'purchase_items');

        // ------------------------------------------------------------------ Sales
        Schema::create('sales', function (Blueprint $t) {
            $t->id();
            $t->tenantLocation();
            $t->string('invoice_number', 40)->nullable();
            $t->string('quotation_number', 40)->nullable();
            $t->string('sale_type', 10)->default('standard');
            $t->string('status', 20)->default('draft');
            $t->unsignedBigInteger('customer_id')->nullable();
            $t->jsonb('customer_snapshot')->nullable();
            $t->string('place_of_supply', 2)->nullable();
            $t->boolean('intra_state')->default(true);
            $t->decimal('total_gross_weight', 18, 3)->default(0);
            $t->decimal('total_net_weight', 18, 3)->default(0);
            $t->money('metal_value');
            $t->money('va_amount');
            $t->money('making_amount');
            $t->money('stone_charge');
            $t->money('other_charges');
            $t->money('gross_amount');
            $t->money('discount_amount');
            $t->money('taxable_amount');
            $t->money('cgst_amount');
            $t->money('sgst_amount');
            $t->money('igst_amount');
            $t->money('tax_amount');
            $t->money('round_off');
            $t->money('invoice_total');
            $t->money('exchange_credit');
            $t->money('advance_applied');
            $t->money('net_payable');
            $t->money('paid_amount');
            $t->money('balance_due');
            $t->money('excess_amount');
            $t->string('excess_settlement', 12)->nullable(); // payout | advance
            $t->money('returned_amount');
            $t->money('cogs_amount');
            $t->jsonb('calc_snapshot')->nullable();
            $t->jsonb('rate_snapshot')->nullable();
            $t->text('notes')->nullable();
            $t->date('valid_until')->nullable();
            $t->unsignedBigInteger('converted_from_id')->nullable();
            $t->unsignedInteger('print_count')->default(0);
            $t->foreignId('created_by')->constrained('users');
            $t->timestampTz('finalized_at')->nullable();
            $t->foreignId('cancelled_by')->nullable()->constrained('users');
            $t->timestampTz('cancelled_at')->nullable();
            $t->text('cancel_reason')->nullable();
            $t->timestampsTz();
            $t->index(['tenant_id', 'location_id', 'status', 'finalized_at']);
            $t->index(['tenant_id', 'customer_id']);
            $t->index(['tenant_id', 'created_by', 'finalized_at']);
        });
        TS::tenantKey('sales');
        TS::tenantFk('sales', 'location_id', 'business_locations');
        TS::tenantFk('sales', 'customer_id', 'customers');
        TS::enum('sales', 'status', ['draft', 'held', 'quotation', 'finalized', 'partially_returned', 'returned', 'cancelled', 'converted']);
        TS::enum('sales', 'sale_type', ['standard', 'quick']);
        TS::check('sales', 'finalized_has_number', "status IN ('draft','held','quotation','converted') OR invoice_number IS NOT NULL");
        TS::check('sales', 'amounts', 'invoice_total >= 0 AND paid_amount >= 0 AND balance_due >= 0 AND exchange_credit >= 0 AND advance_applied >= 0');
        DB::statement('CREATE UNIQUE INDEX sales_unique_invoice ON sales (tenant_id, invoice_number) WHERE invoice_number IS NOT NULL');

        Schema::create('sale_items', function (Blueprint $t) {
            $t->id();
            $t->tenant();
            $t->unsignedBigInteger('sale_id');
            $t->unsignedSmallInteger('line_no');
            $t->unsignedBigInteger('product_id');
            $t->unsignedBigInteger('product_tag_id')->nullable();
            $t->unsignedBigInteger('stock_pool_id')->nullable();
            $t->string('item_name', 160);
            $t->unsignedBigInteger('metal_id');
            $t->unsignedBigInteger('purity_id');
            $t->unsignedBigInteger('category_id')->nullable();
            $t->string('purity_label', 20);
            $t->decimal('fineness', 7, 3);
            $t->string('hsn_code', 10);
            $t->string('huid', 12)->nullable();
            $this->weights($t);
            $t->rate('rate');
            $t->unsignedBigInteger('metal_rate_id')->nullable();
            $t->rate('system_rate');
            $t->boolean('rate_overridden')->default(false);
            $t->money('metal_value');
            $t->string('va_type', 10);
            $t->decimal('va_value', 14, 4)->default(0);
            $t->decimal('va_percent', 10, 4)->default(0);
            $t->weight('va_weight');
            $t->money('va_amount');
            $t->string('making_type', 20);
            $t->decimal('making_value', 14, 4)->default(0);
            $t->money('making_amount');
            $t->money('stone_charge');
            $t->money('hallmark_charge');
            $t->money('other_charge');
            $t->money('gross_amount');
            $t->string('discount_type', 10)->default('none');
            $t->decimal('discount_value', 14, 4)->default(0);
            $t->string('discount_on', 10)->default('total');
            $t->money('discount_amount');
            $this->taxCols($t);
            $t->money('line_total');
            $t->money('cost_amount');
            $t->decimal('returned_quantity', 14, 3)->default(0);
            $t->weight('returned_net_weight');
            $t->unique(['sale_id', 'line_no']);
            $t->index(['tenant_id', 'product_id']);
        });
        TS::tenantKey('sale_items');
        TS::tenantFk('sale_items', 'sale_id', 'sales', 'CASCADE');
        TS::tenantFk('sale_items', 'product_id', 'products');
        TS::tenantFk('sale_items', 'product_tag_id', 'product_tags');
        TS::check('sale_items', 'returned', 'returned_quantity <= quantity AND returned_net_weight <= net_weight');
        TS::check('sale_items', 'weights', 'net_weight = gross_weight - stone_weight - other_weight AND net_weight >= 0 AND quantity > 0');

        Schema::create('sale_returns', function (Blueprint $t) {
            $t->id();
            $t->tenantLocation();
            $t->string('return_number', 40);
            $t->unsignedBigInteger('sale_id');
            $t->unsignedBigInteger('customer_id')->nullable();
            $t->text('reason');
            $t->string('settlement', 12); // refund | credit_note | adjust_due
            $this->taxCols($t);
            $t->money('total_amount');
            $t->money('cost_amount');
            $t->foreignId('created_by')->constrained('users');
            $t->timestampsTz();
            $t->unique(['tenant_id', 'return_number']);
        });
        TS::tenantKey('sale_returns');
        TS::tenantFk('sale_returns', 'location_id', 'business_locations');
        TS::tenantFk('sale_returns', 'sale_id', 'sales');
        TS::enum('sale_returns', 'settlement', ['refund', 'credit_note', 'adjust_due']);

        Schema::create('sale_return_items', function (Blueprint $t) {
            $t->id();
            $t->tenant();
            $t->unsignedBigInteger('sale_return_id');
            $t->unsignedBigInteger('sale_item_id');
            $t->decimal('quantity', 14, 3);
            $t->weight('gross_weight');
            $t->weight('net_weight');
            $t->weight('fine_weight');
            $this->taxCols($t);
            $t->money('total_amount');
            $t->money('cost_amount');
            $t->string('inspection_status', 12)->default('pending');
        });
        TS::tenantFk('sale_return_items', 'sale_return_id', 'sale_returns', 'CASCADE');
        TS::tenantFk('sale_return_items', 'sale_item_id', 'sale_items');
        TS::enum('sale_return_items', 'inspection_status', ['pending', 'sellable', 'damaged']);

        // ------------------------------------------------------------------ Exchange
        Schema::create('exchange_transactions', function (Blueprint $t) {
            $t->id();
            $t->tenantLocation();
            $t->string('exchange_number', 40);
            $t->string('mode', 10)->default('exchange'); // exchange | purchase (standalone)
            $t->unsignedBigInteger('customer_id');
            $t->unsignedBigInteger('sale_id')->nullable();
            $t->string('status', 20)->default('draft');
            $t->weight('total_gross_weight');
            $t->weight('total_net_weight');
            $t->weight('total_fine_weight');
            $t->money('total_value');
            $t->money('total_charges');
            $t->money('credit_amount');
            $t->money('applied_amount');
            $t->money('payout_amount');
            $t->money('advance_amount');
            $t->string('id_proof_type', 30)->nullable();
            $t->string('id_proof_number', 40)->nullable();
            $t->text('remarks')->nullable();
            $t->foreignId('created_by')->constrained('users');
            $t->foreignId('approved_by')->nullable()->constrained('users');
            $t->timestampTz('approved_at')->nullable();
            $t->timestampTz('settled_at')->nullable();
            $t->timestampsTz();
            $t->unique(['tenant_id', 'exchange_number']);
            $t->index(['tenant_id', 'location_id', 'status']);
        });
        TS::tenantKey('exchange_transactions');
        TS::tenantFk('exchange_transactions', 'location_id', 'business_locations');
        TS::tenantFk('exchange_transactions', 'customer_id', 'customers');
        TS::tenantFk('exchange_transactions', 'sale_id', 'sales');
        TS::enum('exchange_transactions', 'status', ['draft', 'pending_approval', 'approved', 'settled', 'rejected', 'cancelled']);
        TS::check('exchange_transactions', 'settlement', 'applied_amount + payout_amount + advance_amount <= credit_amount');

        Schema::create('exchange_items', function (Blueprint $t) {
            $t->id();
            $t->tenant();
            $t->unsignedBigInteger('exchange_transaction_id');
            $t->unsignedBigInteger('metal_id');
            $t->unsignedBigInteger('purity_id')->nullable();
            $t->string('description', 200);
            $t->string('declared_purity', 20)->nullable();
            $t->decimal('tested_fineness', 7, 3);
            $t->weight('gross_weight');
            $t->weight('stone_weight');
            $t->weight('other_weight');
            $t->weight('net_weight');
            $t->string('deduction_type', 10)->default('none');
            $t->decimal('deduction_value', 12, 4)->default(0);
            $t->weight('deduction_weight');
            $t->weight('recoverable_weight');
            $t->weight('fine_weight');
            $t->string('rate_basis', 8);
            $t->rate('rate');
            $t->unsignedBigInteger('metal_rate_id')->nullable();
            $t->money('exchange_value');
            $t->money('testing_charge');
            $t->money('melting_charge');
            $t->money('other_deduction');
            $t->money('credit_amount');
            $t->string('photo_path')->nullable();
            $t->unsignedBigInteger('old_metal_batch_id')->nullable();
        });
        TS::tenantFk('exchange_items', 'exchange_transaction_id', 'exchange_transactions', 'CASCADE');
        TS::tenantFk('exchange_items', 'metal_id', 'metals');
        TS::check('exchange_items', 'weights', 'recoverable_weight <= net_weight AND net_weight = gross_weight - stone_weight - other_weight');

        // ------------------------------------------------------------------ Cash registers
        Schema::create('cash_registers', function (Blueprint $t) {
            $t->id();
            $t->tenantLocation();
            $t->string('name', 60);
            $t->boolean('is_active')->default(true);
            $t->timestampsTz();
            $t->unique(['tenant_id', 'location_id', 'name']);
        });
        TS::tenantKey('cash_registers');
        TS::tenantFk('cash_registers', 'location_id', 'business_locations');

        Schema::create('cash_register_sessions', function (Blueprint $t) {
            $t->id();
            $t->tenantLocation();
            $t->unsignedBigInteger('cash_register_id');
            $t->string('status', 16)->default('open');
            $t->money('opening_cash');
            $t->money('expected_cash');
            $t->money('counted_cash')->nullable();
            $t->money('difference')->nullable();
            $t->jsonb('denominations')->nullable();
            $t->foreignId('opened_by')->constrained('users');
            $t->timestampTz('opened_at');
            $t->foreignId('closed_by')->nullable()->constrained('users');
            $t->timestampTz('closed_at')->nullable();
            $t->foreignId('approved_by')->nullable()->constrained('users');
            $t->text('notes')->nullable();
            $t->timestampsTz();
        });
        TS::tenantKey('cash_register_sessions');
        TS::tenantFk('cash_register_sessions', 'cash_register_id', 'cash_registers');
        TS::enum('cash_register_sessions', 'status', ['open', 'closing_pending', 'closed']);
        DB::statement("CREATE UNIQUE INDEX cash_register_one_open ON cash_register_sessions (cash_register_id) WHERE status <> 'closed'");

        Schema::create('cash_register_movements', function (Blueprint $t) {
            $t->id();
            $t->tenantLocation();
            $t->unsignedBigInteger('cash_register_session_id');
            $t->string('type', 16);
            $t->money('amount'); // signed: + cash in, − cash out
            $t->string('reference_type', 40)->nullable();
            $t->unsignedBigInteger('reference_id')->nullable();
            $t->text('notes')->nullable();
            $t->foreignId('created_by')->constrained('users');
            $t->timestampTz('created_at')->useCurrent();
        });
        TS::tenantFk('cash_register_movements', 'cash_register_session_id', 'cash_register_sessions');
        TS::enum('cash_register_movements', 'type', ['opening', 'sale', 'receipt', 'payout', 'expense', 'refund', 'adjustment']);
        DB::unprepared('CREATE TRIGGER cash_register_movements_immutable BEFORE UPDATE OR DELETE ON cash_register_movements FOR EACH ROW EXECUTE FUNCTION forbid_mutation();');

        // ------------------------------------------------------------------ Payments & ledgers
        Schema::create('payments', function (Blueprint $t) {
            $t->id();
            $t->tenantLocation();
            $t->string('payment_number', 40);
            $t->string('direction', 3); // in | out
            $t->string('purpose', 16);
            $t->string('method', 16);
            $t->money('amount');
            $t->string('reference_no', 80)->nullable();
            $t->string('status', 24)->default('completed');
            $t->unsignedBigInteger('customer_id')->nullable();
            $t->unsignedBigInteger('supplier_id')->nullable();
            $t->string('reference_type', 40)->nullable();
            $t->unsignedBigInteger('reference_id')->nullable();
            $t->unsignedBigInteger('cash_register_session_id')->nullable();
            $t->unsignedBigInteger('reversal_of_id')->nullable();
            $t->text('notes')->nullable();
            $t->foreignId('created_by')->constrained('users');
            $t->timestampTz('paid_at');
            $t->timestampsTz();
            $t->unique(['tenant_id', 'payment_number']);
            $t->index(['tenant_id', 'location_id', 'paid_at']);
            $t->index(['reference_type', 'reference_id']);
        });
        TS::tenantKey('payments');
        TS::tenantFk('payments', 'location_id', 'business_locations');
        TS::tenantFk('payments', 'customer_id', 'customers');
        TS::tenantFk('payments', 'supplier_id', 'suppliers');
        TS::enum('payments', 'direction', ['in', 'out']);
        TS::enum('payments', 'method', ['cash', 'card', 'upi', 'bank', 'cheque', 'advance', 'exchange', 'credit']);
        TS::enum('payments', 'purpose', ['sale', 'purchase', 'receipt', 'refund', 'advance', 'payout', 'expense', 'supplier_advance']);
        TS::enum('payments', 'status', ['completed', 'pending_verification', 'failed', 'reversed']);
        TS::check('payments', 'positive', 'amount > 0');

        Schema::create('payment_allocations', function (Blueprint $t) {
            $t->id();
            $t->tenant();
            $t->unsignedBigInteger('payment_id');
            $t->string('allocatable_type', 20); // sale | purchase
            $t->unsignedBigInteger('allocatable_id');
            $t->money('amount');
            $t->timestampTz('created_at')->useCurrent();
            $t->index(['allocatable_type', 'allocatable_id']);
        });
        TS::tenantFk('payment_allocations', 'payment_id', 'payments');

        foreach (['customer' => 'customers', 'supplier' => 'suppliers'] as $party => $parentTable) {
            Schema::create("{$party}_ledger", function (Blueprint $t) use ($party) {
                $t->id();
                $t->tenant();
                $t->unsignedBigInteger('location_id')->nullable();
                $t->unsignedBigInteger("{$party}_id");
                $t->string('entry_type', 24);
                $t->string('reference_type', 40)->nullable();
                $t->unsignedBigInteger('reference_id')->nullable();
                $t->money('debit');
                $t->money('credit');
                $t->decimal('balance_after', 20, 2);
                $t->string('description', 255)->nullable();
                $t->foreignId('created_by')->nullable()->constrained('users');
                $t->timestampTz('created_at')->useCurrent();
                $t->index(['tenant_id', "{$party}_id", 'created_at']);
            });
            TS::tenantFk("{$party}_ledger", "{$party}_id", $parentTable);
            DB::unprepared("CREATE TRIGGER {$party}_ledger_immutable BEFORE UPDATE OR DELETE ON {$party}_ledger FOR EACH ROW EXECUTE FUNCTION forbid_mutation();");
        }

        // ------------------------------------------------------------------ Double-entry accounting
        Schema::create('accounts', function (Blueprint $t) {
            $t->id();
            $t->tenant();
            $t->string('code', 20);
            $t->string('name', 120);
            $t->string('type', 12);
            $t->boolean('is_system')->default(false);
            $t->timestampsTz();
            $t->unique(['tenant_id', 'code']);
        });
        TS::tenantKey('accounts');
        TS::enum('accounts', 'type', ['asset', 'liability', 'equity', 'income', 'expense']);

        Schema::create('journal_entries', function (Blueprint $t) {
            $t->id();
            $t->tenant();
            $t->unsignedBigInteger('location_id')->nullable();
            $t->date('entry_date');
            $t->string('reference_type', 40)->nullable();
            $t->unsignedBigInteger('reference_id')->nullable();
            $t->string('narration', 255);
            $t->unsignedBigInteger('reversal_of_id')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users');
            $t->timestampTz('created_at')->useCurrent();
            $t->index(['tenant_id', 'entry_date']);
            $t->index(['reference_type', 'reference_id']);
        });
        TS::tenantKey('journal_entries');

        Schema::create('journal_entry_lines', function (Blueprint $t) {
            $t->id();
            $t->tenant();
            $t->unsignedBigInteger('journal_entry_id');
            $t->unsignedBigInteger('account_id');
            $t->money('debit');
            $t->money('credit');
            $t->string('memo', 200)->nullable();
            $t->index(['tenant_id', 'account_id']);
        });
        TS::tenantFk('journal_entry_lines', 'journal_entry_id', 'journal_entries', 'CASCADE');
        TS::tenantFk('journal_entry_lines', 'account_id', 'accounts');
        TS::check('journal_entry_lines', 'one_side', '(debit >= 0 AND credit >= 0) AND (debit = 0 OR credit = 0)');
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION check_journal_balanced() RETURNS trigger AS $$
            DECLARE d numeric; c numeric;
            BEGIN
              SELECT COALESCE(SUM(debit),0), COALESCE(SUM(credit),0) INTO d, c
                FROM journal_entry_lines WHERE journal_entry_id = NEW.journal_entry_id;
              IF d <> c THEN
                RAISE EXCEPTION 'Journal entry % is not balanced (debit %, credit %)', NEW.journal_entry_id, d, c;
              END IF;
              RETURN NULL;
            END; $$ LANGUAGE plpgsql;
            CREATE CONSTRAINT TRIGGER journal_balanced AFTER INSERT OR UPDATE ON journal_entry_lines
              DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION check_journal_balanced();
            CREATE TRIGGER journal_entry_lines_immutable BEFORE UPDATE OR DELETE ON journal_entry_lines
              FOR EACH ROW EXECUTE FUNCTION forbid_mutation();
        SQL);

        // ------------------------------------------------------------------ Expenses
        Schema::create('expense_categories', function (Blueprint $t) {
            $t->id();
            $t->tenant();
            $t->string('name', 80);
            $t->boolean('is_active')->default(true);
            $t->timestampsTz();
            $t->unique(['tenant_id', 'name']);
        });
        TS::tenantKey('expense_categories');

        Schema::create('expenses', function (Blueprint $t) {
            $t->id();
            $t->tenantLocation();
            $t->string('expense_number', 40);
            $t->unsignedBigInteger('expense_category_id');
            $t->date('expense_date');
            $t->money('amount');
            $t->money('tax_amount');
            $t->string('payment_method', 16);
            $t->string('reference_no', 80)->nullable();
            $t->text('description')->nullable();
            $t->string('status', 12)->default('posted');
            $t->unsignedBigInteger('payment_id')->nullable();
            $t->foreignId('created_by')->constrained('users');
            $t->timestampsTz();
            $t->unique(['tenant_id', 'expense_number']);
            $t->index(['tenant_id', 'location_id', 'expense_date']);
        });
        TS::tenantFk('expenses', 'location_id', 'business_locations');
        TS::tenantFk('expenses', 'expense_category_id', 'expense_categories');
        TS::check('expenses', 'positive', 'amount > 0');
        TS::enum('expenses', 'status', ['posted', 'reversed']);

        Schema::create('export_jobs', function (Blueprint $t) {
            $t->id();
            $t->tenant();
            $t->foreignId('user_id')->constrained('users');
            $t->string('report', 60);
            $t->string('format', 6)->default('csv');
            $t->jsonb('filters')->default('{}');
            $t->jsonb('location_ids')->default('[]');
            $t->string('status', 12)->default('queued');
            $t->string('file_path')->nullable();
            $t->text('error')->nullable();
            $t->timestampTz('completed_at')->nullable();
            $t->timestampsTz();
        });
    }

    public function down(): void
    {
        foreach (['export_jobs', 'expenses', 'expense_categories', 'journal_entry_lines', 'journal_entries', 'accounts',
            'supplier_ledger', 'customer_ledger', 'payment_allocations', 'payments', 'cash_register_movements',
            'cash_register_sessions', 'cash_registers', 'exchange_items', 'exchange_transactions', 'sale_return_items',
            'sale_returns', 'sale_items', 'sales', 'purchase_return_items', 'purchase_returns', 'purchase_items', 'purchases'] as $tbl) {
            Schema::dropIfExists($tbl);
        }
        DB::unprepared('DROP FUNCTION IF EXISTS check_journal_balanced() CASCADE');
    }
};
