<?php

namespace Tests\Feature;

use App\Jobs\ExportReportJob;
use App\Models\AuditLog;
use App\Models\ExportJob;
use App\Models\Product;
use App\Models\Role;
use App\Models\Sale;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SecurityIsolationTest extends TestCase
{
    public function test_tenant_a_cannot_read_tenant_b_records_by_id(): void
    {
        $a = $this->world();
        $b = $this->world();
        $this->as($a['admin'], $a['main']->id)->getJson('/api/v1/products/'.$b['tagged']->id)->assertNotFound();
        $this->as($a['admin'], $a['main']->id)->getJson('/api/v1/customers/'.$b['customer']->id)->assertNotFound();
        $this->as($a['admin'], $a['main']->id)->getJson('/api/v1/purchases/'.$b['purchase']->id)->assertNotFound();
        $this->as($a['admin'], $a['main']->id)->putJson('/api/v1/customers/'.$b['customer']->id, ['name' => 'hacked'])->assertNotFound();
        $list = $this->as($a['admin'], $a['main']->id)->getJson('/api/v1/products?per_page=100')->assertOk()->json('data');
        $this->assertEmpty(array_filter($list, fn ($p) => $p['id'] === $b['tagged']->id));
    }

    public function test_tenant_cannot_use_another_tenants_location_header(): void
    {
        $a = $this->world();
        $b = $this->world();
        $this->as($a['admin'], $b['main']->id)->getJson('/api/v1/me')->assertStatus(403)->assertJsonPath('code', 'location_forbidden');
    }

    public function test_payload_cannot_reference_foreign_tenant_ids(): void
    {
        $a = $this->world();
        $b = $this->world();
        $this->openRegister($a, $a['admin'], $a['main']->id);
        // Foreign customer id is rejected by tenant-scoped validation; foreign tag is not found at location.
        $this->as($a['admin'], $a['main']->id, 'x1')->postJson('/api/v1/sales', ['customer_id' => $b['customer']->id, 'items' => [['product_tag_id' => $a['tags'][0]->id]]])->assertStatus(422);
        $this->as($a['admin'], $a['main']->id, 'x2')->postJson('/api/v1/sales', ['items' => [['product_tag_id' => $b['tags'][0]->id]], 'payments' => [['method' => 'cash', 'amount' => '1']]])->assertStatus(422);
        $this->assertSame('in_stock', DB::table('product_tags')->where('id', $b['tags'][0]->id)->value('status') ?? 'in_stock');
    }

    public function test_row_level_security_blocks_raw_queries_without_context(): void
    {
        $a = $this->world();
        DB::statement("SELECT set_config('app.tenant_id', '', false)");
        $this->assertSame(0, DB::table('products')->count());
        $this->assertSame(0, DB::table('sales')->count());
        DB::statement("SELECT set_config('app.tenant_id', ?, false)", [(string) $a['tenant']->id]);
        $this->assertGreaterThan(0, DB::table('products')->count());
        // Inserting a row for another tenant violates the RLS WITH CHECK policy.
        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('customers')->insert(['tenant_id' => $a['tenant']->id + 999999, 'name' => 'x', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_location_user_cannot_access_unassigned_location(): void
    {
        $w = $this->world();
        $cashier = $this->staff($w, 'Cashier', [$w['main']->id]);
        $this->as($cashier, $w['branch']->id)->getJson('/api/v1/sales')->assertStatus(403);
        // Records at the other location are invisible even by id.
        $this->inContext($w, $w['admin'], $w['branch']->id);
        $held = app(\App\Services\Sales\SaleService::class)->saveDraft(['items' => [['product_id' => $w['bulk']->id, 'gross_weight' => '1']]], $w['admin'], 'quotation');
        $this->as($cashier, $w['main']->id)->getJson('/api/v1/sales/'.$held->id)->assertNotFound();
        // location_ids filter cannot widen scope
        $rows = $this->as($cashier, $w['main']->id)->getJson('/api/v1/sales?status=quotation&location_ids='.$w['branch']->id)->assertOk()->json('data');
        $this->assertCount(0, $rows);
    }

    public function test_multi_location_user_sees_only_assigned_locations(): void
    {
        $w = $this->world();
        $inv = $this->staff($w, 'Inventory Manager', [$w['main']->id, $w['branch']->id]);
        $locs = $this->as($inv, $w['main']->id)->getJson('/api/v1/me')->assertOk()->json('data.locations');
        $this->assertEqualsCanonicalizing([$w['main']->id, $w['branch']->id], array_column($locs, 'id'));
        $single = $this->staff($w, 'Cashier', [$w['main']->id]);
        // single location is auto-selected without header
        $this->app['auth']->forgetGuards();
        $this->actingAs($single, 'web')->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.current_location_id', $w['main']->id);
    }

    public function test_unauthorized_role_cannot_view_profit_or_cost(): void
    {
        $w = $this->world();
        $sales = $this->staff($w, 'Sales Executive', [$w['main']->id]);
        $this->as($sales, $w['main']->id)->getJson('/api/v1/reports/profit.invoice')->assertStatus(403);
        $tags = $this->as($sales, $w['main']->id)->getJson('/api/v1/tags')->assertOk()->json('data');
        $this->assertArrayNotHasKey('cost_amount', $tags[0]);
        $dash = $this->as($sales, $w['main']->id)->getJson('/api/v1/dashboard')->assertOk()->json('data.today');
        $this->assertArrayNotHasKey('gross_profit', $dash);
    }

    public function test_user_cannot_escalate_privileges(): void
    {
        $w = $this->world();
        $manager = $this->staff($w, 'Branch Manager', [$w['main']->id]);
        $admin = Role::where('name', 'Business Admin')->first();
        // Manager cannot create a user with the admin role (has permissions manager lacks).
        $this->as($manager, $w['main']->id)->postJson('/api/v1/users', [
            'name' => 'Evil', 'email' => 'evil@test.local', 'password' => 'Secret@12345',
            'location_ids' => [$w['main']->id], 'roles' => [['role_id' => $admin->id]],
        ])->assertStatus(403);
        // Manager cannot assign a location they are not assigned to.
        $cashierRole = Role::where('name', 'Cashier')->first();
        $this->as($manager, $w['main']->id)->postJson('/api/v1/users', [
            'name' => 'X', 'email' => 'x@test.local', 'password' => 'Secret@12345',
            'location_ids' => [$w['branch']->id], 'roles' => [['role_id' => $cashierRole->id]],
        ])->assertStatus(403);
        // Manager cannot change own access.
        $this->as($manager, $w['main']->id)->putJson('/api/v1/users/'.$manager->id, [
            'name' => 'Me', 'status' => 'active', 'location_ids' => [$w['main']->id], 'roles' => [['role_id' => $admin->id]],
        ])->assertStatus(403);
        // Admin can create a role only with permissions they hold; manager lacks roles.manage.
        $this->as($manager, $w['main']->id)->postJson('/api/v1/roles', ['name' => 'Sneaky', 'max_discount_percent' => 0, 'max_rate_override_percent' => 0, 'permissions' => ['roles.manage']])->assertStatus(403);
    }

    public function test_revoked_permission_takes_effect_immediately(): void
    {
        $w = $this->world();
        $cashier = $this->staff($w, 'Cashier', [$w['main']->id]);
        $this->as($cashier, $w['main']->id)->getJson('/api/v1/sales')->assertOk();
        $role = Role::where('name', 'Cashier')->first();
        $perms = $role->permissions()->pluck('key')->reject(fn ($k) => $k === 'sales.view')->values()->all();
        $this->as($w['admin'], $w['main']->id)->putJson('/api/v1/roles/'.$role->id, ['name' => 'Cashier', 'max_discount_percent' => 2, 'max_rate_override_percent' => 0, 'permissions' => $perms])->assertOk();
        $this->as($cashier->fresh(), $w['main']->id)->getJson('/api/v1/sales')->assertStatus(403);
    }

    public function test_suspended_user_and_tenant_are_blocked(): void
    {
        $w = $this->world();
        $cashier = $this->staff($w, 'Cashier', [$w['main']->id]);
        $cashier->forceFill(['status' => 'suspended'])->save();
        $this->as($cashier, $w['main']->id)->getJson('/api/v1/me')->assertStatus(403)->assertJsonPath('code', 'account_inactive');
        Tenant::whereKey($w['tenant']->id)->update(['status' => 'suspended']);
        $this->as($w['admin'], $w['main']->id)->getJson('/api/v1/me')->assertStatus(403)->assertJsonPath('code', 'tenant_suspended');
    }

    public function test_login_lockout_after_failed_attempts(): void
    {
        $w = $this->world();
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Referer' => 'http://localhost:5174/']); // browser SPA origin → stateful session
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/login', ['email' => $w['admin']->email, 'password' => 'wrong'])->assertStatus(422);
        }
        // Correct password is refused while locked (throttle may answer first with 429).
        $status = $this->postJson('/api/v1/auth/login', ['email' => $w['admin']->email, 'password' => 'Secret@12345'])->status();
        $this->assertContains($status, [422, 429]);
        $this->assertNotNull($w['admin']->fresh()->locked_until);
        $this->assertTrue($w['admin']->fresh()->locked_until->isFuture());
    }

    public function test_super_admin_needs_audited_support_session_and_is_read_only(): void
    {
        $w = $this->world();
        $sa = new User();
        $sa->forceFill(['name' => 'SA', 'email' => 'sa'.uniqid().'@test.local', 'password' => 'Secret@12345', 'is_super_admin' => true, 'status' => 'active'])->save();
        $this->as($sa, $w['main']->id)->getJson('/api/v1/products')->assertStatus(403)->assertJsonPath('code', 'support_session_required');
        $session = $this->ctx()->asPlatform(fn () => \App\Models\SupportSession::create(['tenant_id' => $w['tenant']->id, 'super_admin_id' => $sa->id, 'reason' => 'Ticket 123 investigation', 'starts_at' => now(), 'expires_at' => now()->addMinutes(10)]));
        $this->as($sa, $w['main']->id)->withHeaders(['X-Support-Session' => (string) $session->id])->getJson('/api/v1/products')->assertOk();
        $this->as($sa, $w['main']->id)->withHeaders(['X-Support-Session' => (string) $session->id])->postJson('/api/v1/customers', ['name' => 'x'])->assertStatus(403)->assertJsonPath('code', 'support_read_only');
        // Platform namespace requires MFA.
        $this->as($sa, $w['main']->id)->getJson('/api/platform/v1/dashboard')->assertStatus(403)->assertJsonPath('code', 'mfa_setup_required');
    }

    public function test_exports_and_background_jobs_respect_tenant_and_permissions(): void
    {
        $a = $this->world();
        $b = $this->world();
        $this->ctx()->setTenant($a['tenant']->id, $a['admin']->id);
        $job = ExportJob::create(['user_id' => $a['admin']->id, 'report' => 'inventory.current', 'filters' => [], 'location_ids' => [$a['main']->id, $b['main']->id], 'status' => 'queued']);
        (new ExportReportJob($a['tenant']->id, $a['admin']->id, $job->id))->handle(app(\App\Support\Tenancy\TenantContext::class), app(\App\Services\Access\AccessService::class), app(\App\Services\Reports\ReportService::class));
        $this->assertFalse($this->ctx()->hasTenant()); // job cleared context
        $this->ctx()->setTenant($a['tenant']->id, $a['admin']->id);
        $job->refresh();
        $this->assertSame('completed', $job->status);
        $csv = \Illuminate\Support\Facades\Storage::disk('local')->get($job->file_path);
        $this->assertStringStartsWith("tenants/{$a['tenant']->id}/", $job->file_path);
        $this->assertStringContainsString('Gold', $csv);
        // Another tenant's user cannot download it.
        $this->as($b['admin'], $b['main']->id)->get('/api/v1/reports/exports/'.$job->id.'/download')->assertNotFound();
        // A user without export permission cannot export.
        $sales = $this->staff($a, 'Sales Executive', [$a['main']->id]);
        $this->as($sales, $a['main']->id)->get('/api/v1/reports/inventory.current/export')->assertStatus(403);
    }

    public function test_audit_logs_capture_changes_and_are_append_only(): void
    {
        $w = $this->world();
        $this->as($w['admin'], $w['main']->id)->putJson('/api/v1/products/'.$w['bulk']->id, [
            'name' => 'Renamed', 'metal_id' => $w['gold']->id, 'category_id' => $w['bulk']->category_id, 'purity_id' => $w['bulk']->purity_id,
            'va_type' => 'percent', 'making_type' => 'per_gram',
        ])->assertOk();
        $log = AuditLog::where('action', 'product.updated')->where('entity_id', $w['bulk']->id)->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertSame('Renamed', $log->new_values['name']);
        $this->assertNotNull($log->request_id);
        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('audit_logs')->where('id', $log->id)->update(['action' => 'tamper']);
    }

    public function test_rate_history_is_immutable(): void
    {
        $this->world();
        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('metal_rates')->limit(1)->update(['rate_per_gram' => 1]);
    }
}
