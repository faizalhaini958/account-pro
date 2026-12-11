<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\Concerns\CreatesTenantMembers;
use Tests\TestCase;

/** P4-04 */
class RepositoryHygieneTest extends TestCase
{
    use CreatesTenantMembers;
    use RefreshDatabase;

    public function test_public_cache_wipe_script_is_gone(): void
    {
        $this->assertFileDoesNotExist(base_path('clear-cache.php'));
        $this->assertFileDoesNotExist(public_path('clear-cache.php'));
    }

    public function test_super_admin_can_clear_caches_from_the_dashboard(): void
    {
        Artisan::shouldReceive('call')->once()->with('optimize:clear');
        $admin = User::factory()->create(['is_super_admin' => true]);

        $this->actingAs($admin)->post(route('admin.maintenance.clear-cache'))
            ->assertRedirect()
            ->assertSessionHas('success');
    }

    public function test_company_owner_cannot_clear_caches(): void
    {
        $this->seedRoles(); // seeding itself goes through Artisan
        $owner = $this->memberWithRole(Tenant::factory()->create(), 'owner');
        Artisan::shouldReceive('call')->never();

        $this->actingAs($owner)->post(route('admin.maintenance.clear-cache'))->assertForbidden();
    }
}
