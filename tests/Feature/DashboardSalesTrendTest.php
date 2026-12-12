<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Dashboard → Sales Trend always has the last seven days, including days without sales. */
class DashboardSalesTrendTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-12 15:30:00');
        $this->tenant = Tenant::factory()->create();
        TenantContext::setTenant($this->tenant);
        $user = User::factory()->create(['is_super_admin' => true, 'current_tenant_id' => $this->tenant->id]);
        $user->tenants()->attach($this->tenant->id, ['is_active' => true]);
        $this->actingAs($user);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function invoice(string $date, float $total, string $status = 'posted'): void
    {
        Invoice::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => Customer::factory()->create(['tenant_id' => $this->tenant->id])->id,
            'date' => $date, 'status' => $status, 'subtotal' => $total, 'total' => $total,
        ]);
    }

    public function test_a_week_without_sales_still_has_seven_zero_days(): void
    {
        $this->invoice('2026-06-16', 5828.09);

        $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
            ->has('chartData', 7)
            ->where('chartData.0', ['date' => '2026-12-06', 'total' => 0])
            ->where('chartData.6', ['date' => '2026-12-12', 'total' => 0])
            ->etc());
    }

    public function test_sums_each_day_from_six_days_ago_through_today_and_skips_void(): void
    {
        $this->invoice('2026-12-05', 999);           // before the window
        $this->invoice('2026-12-06', 100);           // first day of the window
        $this->invoice('2026-12-06', 50.5);
        $this->invoice('2026-12-09', 80, 'void');
        $this->invoice('2026-12-12', 20);

        $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
            ->where('chartData.0.total', 150.5)
            ->where('chartData.3.total', 0)
            ->where('chartData.6.total', 20)
            ->etc());
    }
}
