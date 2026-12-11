<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Tenant;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use LogicException;
use Tests\TestCase;

/** P3-14 */
class TenantScopeFailClosedTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $a;

    private Tenant $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = Tenant::factory()->create();
        $this->b = Tenant::factory()->create();

        foreach ([$this->a, $this->b] as $tenant) {
            TenantContext::run($tenant, fn () => Product::create(['name' => "Produk {$tenant->id}", 'type' => 'service', 'retail_price' => 1, 'purchase_cost' => 0]));
        }
        TenantContext::clear();
    }

    public function test_no_company_in_context_returns_nothing(): void
    {
        $this->assertSame(0, Product::count());
        $this->assertNull(Product::first());
    }

    public function test_run_scopes_to_one_company_and_restores_the_previous_context(): void
    {
        TenantContext::setTenant($this->b);

        $names = TenantContext::run($this->a, fn () => Product::pluck('name')->all());

        $this->assertSame(["Produk {$this->a->id}"], $names);
        $this->assertSame($this->b->id, TenantContext::getTenantId());
    }

    public function test_bypass_reads_across_companies_deliberately(): void
    {
        $this->assertSame(2, TenantContext::bypass(fn () => Product::count()));
        $this->assertSame(0, Product::count(), 'bypass ends with the callback');
    }

    public function test_creating_without_a_company_throws(): void
    {
        $this->expectException(LogicException::class);

        Product::create(['name' => 'Yatim', 'type' => 'service', 'retail_price' => 1, 'purchase_cost' => 0]);
    }

    public function test_queued_jobs_run_as_the_company_that_dispatched_them(): void
    {
        config(['queue.default' => 'database']);

        TenantContext::run($this->a, function () {
            dispatch(function () {
                Cache::put('p3-14:seen', [TenantContext::getTenantId(), Product::count()]);
            });
        });
        TenantContext::clear();

        Artisan::call('queue:work', ['--once' => true, '--stop-when-empty' => true]);

        $this->assertSame([$this->a->id, 1], Cache::get('p3-14:seen'));
        $this->assertNull(TenantContext::getTenantId(), 'worker restores the empty context');
    }
}
