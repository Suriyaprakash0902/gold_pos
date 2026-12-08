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
        Schema::create('subscriptions', function (Blueprint $t) {
            $t->id();
            $t->tenant();
            $t->foreignId('plan_id')->constrained('subscription_plans');
            $t->string('status', 20)->default('active');
            $t->string('billing_cycle', 10)->default('yearly');
            $t->date('starts_on');
            $t->date('ends_on');
            $t->unsignedSmallInteger('grace_days')->default(7);
            $t->unsignedInteger('max_locations_override')->nullable();
            $t->unsignedInteger('max_users_override')->nullable();
            $t->text('notes')->nullable();
            $t->timestampsTz();
            $t->index(['tenant_id', 'status']);
        });
        TS::enum('subscriptions', 'status', ['trial', 'active', 'expired', 'cancelled']);
        TS::check('subscriptions', 'dates', 'ends_on >= starts_on');

        Schema::create('business_locations', function (Blueprint $t) {
            $t->id();
            $t->tenant();
            $t->string('code', 20);
            $t->string('name', 160);
            $t->text('address')->nullable();
            $t->string('city', 80)->nullable();
            $t->string('state', 80)->nullable();
            $t->string('state_code', 2)->nullable();
            $t->string('pincode', 10)->nullable();
            $t->string('phone', 20)->nullable();
            $t->string('gstin', 15)->nullable();
            $t->string('invoice_prefix', 12);
            $t->jsonb('settings')->default('{}');
            $t->boolean('is_active')->default(true);
            $t->timestampsTz();
            $t->softDeletesTz();
            $t->unique(['tenant_id', 'code']);
            $t->unique(['tenant_id', 'invoice_prefix']);
        });
        TS::tenantKey('business_locations');

        Schema::create('user_location_assignments', function (Blueprint $t) {
            $t->id();
            $t->tenant();
            $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $t->unsignedBigInteger('location_id');
            $t->foreignId('assigned_by')->nullable()->constrained('users');
            $t->timestampsTz();
            $t->unique(['user_id', 'location_id']);
            $t->index(['tenant_id', 'location_id']);
        });
        TS::tenantFk('user_location_assignments', 'location_id', 'business_locations', 'CASCADE');

        Schema::create('permissions', function (Blueprint $t) {
            $t->id();
            $t->string('key', 80)->unique();
            $t->string('module', 40);
            $t->string('action', 40);
            $t->string('label', 120);
            $t->string('description')->nullable();
            $t->boolean('is_sensitive')->default(false);
            $t->unsignedSmallInteger('sort')->default(0);
        });

        Schema::create('roles', function (Blueprint $t) {
            $t->id();
            $t->tenant();
            $t->string('name', 80);
            $t->string('description')->nullable();
            $t->boolean('is_system')->default(false);
            $t->decimal('max_discount_percent', 7, 3)->default(0);
            $t->decimal('max_rate_override_percent', 7, 3)->default(0);
            $t->timestampsTz();
            $t->unique(['tenant_id', 'name']);
        });
        TS::tenantKey('roles');

        Schema::create('role_permissions', function (Blueprint $t) {
            $t->id();
            $t->tenant();
            $t->unsignedBigInteger('role_id');
            $t->foreignId('permission_id')->constrained('permissions')->cascadeOnDelete();
            $t->unique(['role_id', 'permission_id']);
        });
        TS::tenantFk('role_permissions', 'role_id', 'roles', 'CASCADE');

        Schema::create('user_role_assignments', function (Blueprint $t) {
            $t->id();
            $t->tenant();
            $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $t->unsignedBigInteger('role_id');
            $t->unsignedBigInteger('location_id')->nullable(); // NULL = every assigned location
            $t->foreignId('assigned_by')->nullable()->constrained('users');
            $t->timestampsTz();
            $t->index(['tenant_id', 'user_id']);
        });
        TS::tenantFk('user_role_assignments', 'role_id', 'roles', 'CASCADE');
        TS::tenantFk('user_role_assignments', 'location_id', 'business_locations', 'CASCADE');
        DB::statement('CREATE UNIQUE INDEX user_role_assignments_unique ON user_role_assignments (user_id, role_id, COALESCE(location_id, 0))');

        Schema::create('permission_change_logs', function (Blueprint $t) {
            $t->id();
            $t->tenant();
            $t->foreignId('actor_id')->nullable()->constrained('users');
            $t->string('subject_type', 20); // role | user
            $t->unsignedBigInteger('subject_id');
            $t->jsonb('added')->default('[]');
            $t->jsonb('removed')->default('[]');
            $t->timestampTz('created_at')->useCurrent();
            $t->index(['tenant_id', 'subject_type', 'subject_id']);
        });

        Schema::create('login_activities', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->nullable()->constrained('tenants');
            $t->foreignId('user_id')->nullable()->constrained('users');
            $t->string('email', 160)->nullable();
            $t->string('event', 30);
            $t->string('ip_address', 45)->nullable();
            $t->text('user_agent')->nullable();
            $t->timestampTz('created_at')->useCurrent();
            $t->index(['tenant_id', 'created_at']);
            $t->index(['user_id', 'created_at']);
        });

        Schema::create('audit_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->nullable()->constrained('tenants');
            $t->unsignedBigInteger('location_id')->nullable();
            $t->foreignId('actor_id')->nullable()->constrained('users');
            $t->unsignedBigInteger('impersonator_id')->nullable();
            $t->string('action', 80);
            $t->string('entity_type', 80)->nullable();
            $t->unsignedBigInteger('entity_id')->nullable();
            $t->jsonb('old_values')->nullable();
            $t->jsonb('new_values')->nullable();
            $t->text('reason')->nullable();
            $t->string('ip_address', 45)->nullable();
            $t->text('user_agent')->nullable();
            $t->string('request_id', 64)->nullable();
            $t->timestampTz('created_at')->useCurrent();
            $t->index(['tenant_id', 'created_at']);
            $t->index(['tenant_id', 'entity_type', 'entity_id']);
            $t->index(['tenant_id', 'location_id', 'created_at']);
        });
        // Append-only: updates and deletes are rejected at the database level.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION forbid_mutation() RETURNS trigger AS $$
            BEGIN
              RAISE EXCEPTION '% is append-only', TG_TABLE_NAME;
            END; $$ LANGUAGE plpgsql;
            CREATE TRIGGER audit_logs_append_only BEFORE UPDATE OR DELETE ON audit_logs
              FOR EACH ROW EXECUTE FUNCTION forbid_mutation();
        SQL);

        Schema::create('idempotency_keys', function (Blueprint $t) {
            $t->id();
            $t->tenant();
            $t->foreignId('user_id')->constrained('users');
            $t->string('key', 100);
            $t->string('endpoint', 120);
            $t->string('request_hash', 64);
            $t->string('status', 20)->default('processing');
            $t->unsignedSmallInteger('response_code')->nullable();
            $t->jsonb('response_body')->nullable();
            $t->timestampsTz();
            $t->unique(['tenant_id', 'key']);
        });

        Schema::create('notifications', function (Blueprint $t) {
            $t->id();
            $t->tenant();
            $t->unsignedBigInteger('location_id')->nullable();
            $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $t->string('type', 60);
            $t->string('title', 200);
            $t->text('body')->nullable();
            $t->string('link')->nullable();
            $t->timestampTz('read_at')->nullable();
            $t->timestampTz('created_at')->useCurrent();
            $t->index(['user_id', 'read_at']);
        });

        Schema::create('approval_requests', function (Blueprint $t) {
            $t->id();
            $t->tenant();
            $t->unsignedBigInteger('location_id')->nullable();
            $t->string('type', 40);
            $t->string('status', 20)->default('pending');
            $t->string('subject_type', 80)->nullable();
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->string('title', 200);
            $t->jsonb('payload')->default('{}');
            $t->money('amount')->nullable();
            $t->text('reason');
            $t->foreignId('requested_by')->constrained('users');
            $t->foreignId('decided_by')->nullable()->constrained('users');
            $t->text('decision_note')->nullable();
            $t->timestampTz('decided_at')->nullable();
            $t->timestampTz('expires_at')->nullable();
            $t->timestampsTz();
            $t->index(['tenant_id', 'status', 'type']);
            $t->index(['tenant_id', 'location_id', 'status']);
            $t->index(['subject_type', 'subject_id']);
        });
        TS::enum('approval_requests', 'status', ['pending', 'approved', 'rejected', 'cancelled', 'expired']);
        TS::check('approval_requests', 'self_approval', 'decided_by IS NULL OR decided_by <> requested_by');
        TS::tenantFk('approval_requests', 'location_id', 'business_locations');

        Schema::create('support_sessions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained('tenants');
            $t->foreignId('super_admin_id')->constrained('users');
            $t->text('reason');
            $t->string('access_mode', 12)->default('read_only');
            $t->timestampTz('starts_at');
            $t->timestampTz('expires_at');
            $t->timestampTz('ended_at')->nullable();
            $t->timestampsTz();
        });
        TS::enum('support_sessions', 'access_mode', ['read_only']);

        Schema::create('invoice_sequences', function (Blueprint $t) {
            $t->id();
            $t->tenantLocation();
            $t->string('doc_type', 20); // sale, quotation, purchase, exchange, credit_note, transfer ...
            $t->string('financial_year', 9); // 2026-27
            $t->unsignedBigInteger('last_number')->default(0);
            $t->timestampsTz();
            $t->unique(['tenant_id', 'location_id', 'doc_type', 'financial_year']);
        });
        TS::tenantFk('invoice_sequences', 'location_id', 'business_locations');
    }

    public function down(): void
    {
        foreach (['invoice_sequences', 'support_sessions', 'approval_requests', 'notifications', 'idempotency_keys',
            'audit_logs', 'login_activities', 'permission_change_logs', 'user_role_assignments', 'role_permissions',
            'roles', 'permissions', 'user_location_assignments', 'business_locations', 'subscriptions'] as $tbl) {
            Schema::dropIfExists($tbl);
        }
        DB::unprepared('DROP FUNCTION IF EXISTS forbid_mutation() CASCADE');
    }
};
