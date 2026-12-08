<?php

use App\Support\Database\TenantSchema as TS;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_plans', function (Blueprint $t) {
            $t->id();
            $t->string('code', 40)->unique();
            $t->string('name', 120);
            $t->money('price_monthly');
            $t->money('price_yearly');
            $t->unsignedInteger('max_locations')->default(1);
            $t->unsignedInteger('max_users')->default(5);
            $t->jsonb('features')->default('[]');
            $t->boolean('is_active')->default(true);
            $t->timestampsTz();
        });

        Schema::create('tenants', function (Blueprint $t) {
            $t->id();
            $t->string('code', 30)->unique();
            $t->string('name', 160);
            $t->string('legal_name', 200)->nullable();
            $t->string('gstin', 15)->nullable();
            $t->string('pan', 10)->nullable();
            $t->string('logo_path')->nullable();
            $t->text('address')->nullable();
            $t->string('state_code', 2)->nullable();
            $t->string('phone', 20)->nullable();
            $t->string('email', 160)->nullable();
            $t->string('currency', 3)->default('INR');
            $t->string('timezone', 64)->default('Asia/Kolkata');
            $t->unsignedTinyInteger('financial_year_start_month')->default(4);
            $t->string('status', 20)->default('active');
            $t->text('suspension_reason')->nullable();
            $t->jsonb('settings')->default('{}');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        TS::enum('tenants', 'status', ['active', 'suspended', 'inactive']);

        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->nullable()->constrained('tenants')->restrictOnDelete();
            $t->string('name', 120);
            $t->string('email', 160);
            $t->string('phone', 20)->nullable();
            $t->string('password');
            $t->boolean('is_super_admin')->default(false);
            $t->string('status', 20)->default('active');
            $t->unsignedInteger('failed_login_count')->default(0);
            $t->timestampTz('locked_until')->nullable();
            $t->text('mfa_secret')->nullable();
            $t->boolean('mfa_enabled')->default(false);
            $t->unsignedInteger('permissions_version')->default(1);
            $t->unsignedBigInteger('default_location_id')->nullable();
            $t->timestampTz('last_login_at')->nullable();
            $t->timestampTz('password_changed_at')->nullable();
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
            $t->unique('email');
            $t->index(['tenant_id', 'status']);
        });
        TS::enum('users', 'status', ['active', 'suspended', 'locked', 'inactive']);
        TS::check('users', 'super_admin_no_tenant', '(is_super_admin AND tenant_id IS NULL) OR (NOT is_super_admin AND tenant_id IS NOT NULL)');

        Schema::create('password_reset_tokens', function (Blueprint $t) {
            $t->string('email')->primary();
            $t->string('token');
            $t->timestampTz('created_at')->nullable();
        });

        Schema::create('sessions', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->foreignId('user_id')->nullable()->index();
            $t->string('ip_address', 45)->nullable();
            $t->text('user_agent')->nullable();
            $t->longText('payload');
            $t->integer('last_activity')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sessions');
        Schema::dropIfExists('password_reset_tokens');
        Schema::dropIfExists('users');
        Schema::dropIfExists('tenants');
        Schema::dropIfExists('subscription_plans');
    }
};
