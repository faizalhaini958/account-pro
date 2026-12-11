<?php

namespace Tests\Feature;

use App\Exports\AuditLogExport;
use App\Models\AuditLog;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuditLogNavigationTest extends TestCase
{
    use RefreshDatabase;

    public function test_audit_log_page_loads_with_the_actual_table_columns(): void
    {
        // Tenant pages need a company, even for a super admin (P3-01).
        $admin = User::factory()->create(['is_super_admin' => true, 'current_tenant_id' => Tenant::factory()->create()->id]);

        $this->actingAs($admin)->get('/audit-logs')->assertOk();
    }

    public function test_reports_index_loads_from_its_separate_route(): void
    {
        $admin = User::factory()->create(['is_super_admin' => true, 'current_tenant_id' => Tenant::factory()->create()->id]);

        $this->actingAs($admin)->get('/reports')->assertOk();
    }

    public function test_tenant_user_with_permissions_can_open_both_pages(): void
    {
        $tenant = Tenant::create(['name' => 'Test Company', 'slug' => 'test-company']);
        $role = Role::create(['name' => 'Owner', 'slug' => 'owner']);

        foreach (['reports.view', 'audit-log.view'] as $slug) {
            $permission = Permission::create([
                'name' => $slug,
                'slug' => $slug,
                'module' => explode('.', $slug)[0],
            ]);
            $role->permissions()->attach($permission);
        }

        $user = User::factory()->create(['current_tenant_id' => $tenant->id]);
        $tenant->users()->attach($user->id, ['role_id' => $role->id, 'is_active' => true]);

        $log = AuditLog::create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'action' => 'created',
            'model_type' => User::class,
            'model_id' => $user->id,
        ]);

        $this->actingAs($user)->get('/reports')->assertOk();
        $index = $this->actingAs($user)->get('/audit-logs')->assertOk();
        $this->assertSame('created', $index->inertiaProps('logs.data.0.event'));
        $this->assertSame($user->id, $index->inertiaProps('logs.data.0.auditable_id'));

        $detail = $this->actingAs($user)->get("/audit-logs/{$log->id}")->assertOk();
        $this->assertSame('created', $detail->inertiaProps('log.event'));
        $this->assertSame($user->id, $detail->inertiaProps('log.auditable_id'));

        $exportRow = (new AuditLogExport(collect([$log])))->map($log);
        $this->assertSame('Created', $exportRow[3]);
        $this->assertSame('User', $exportRow[4]);
        $this->assertSame($user->id, $exportRow[5]);
    }
}
