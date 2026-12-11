<?php

namespace Tests\Feature;

use App\Models\Supplier;
use App\Models\Tenant;
use App\Services\NumberingService;
use App\Services\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** P1-05 */
class DocumentNumberPerTenantTest extends TestCase
{
    use RefreshDatabase;

    public function test_two_tenants_can_use_the_same_numbers_on_the_same_day(): void
    {
        $numbers = [];

        foreach ([Tenant::factory()->create(), Tenant::factory()->create()] as $tenant) {
            TenantContext::setTenant($tenant);
            $numbering = app(NumberingService::class);

            $row = [
                'expenses' => $numbering->generate('expense', 'EXP-'),
                'purchase_invoices' => $numbering->generate('purchase_invoice', 'BILL-'),
                'supplier_payments' => $numbering->generate('payment', 'PV-'),
                'cash_transactions' => 'CS-'.now()->format('Ymd').'-0001',
                'payment_vouchers' => 'PV-00001',
            ];

            foreach ($row as $table => $number) {
                $this->insert($table, $tenant, $number);
            }

            $numbers[] = $row;
        }

        $this->assertSame($numbers[0], $numbers[1]);
        foreach ($numbers[0] as $table => $number) {
            $this->assertSame(2, DB::table($table)->where('number', $number)->count(), $table);
        }
    }

    public function test_numbers_are_still_unique_within_one_tenant(): void
    {
        $tenant = Tenant::factory()->create();
        TenantContext::setTenant($tenant);

        foreach (['expenses', 'purchase_invoices', 'supplier_payments', 'cash_transactions', 'payment_vouchers'] as $table) {
            $this->insert($table, $tenant, 'DUP-1');

            try {
                $this->insert($table, $tenant, 'DUP-1');
                $this->fail("{$table} accepted a duplicate number in the same tenant");
            } catch (UniqueConstraintViolationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    private function insert(string $table, Tenant $tenant, string $number): void
    {
        $supplierId = fn () => Supplier::factory()->create(['tenant_id' => $tenant->id])->id;

        $columns = match ($table) {
            'expenses' => ['description' => 'x', 'amount' => 10, 'payment_method' => 'cash'],
            'purchase_invoices' => ['supplier_id' => $supplierId()],
            'supplier_payments' => ['supplier_id' => $supplierId(), 'amount' => 10, 'payment_method' => 'cash'],
            'cash_transactions' => ['description' => 'x', 'amount' => 10, 'total' => 10],
            'payment_vouchers' => ['payee' => 'x', 'amount' => 10, 'description' => 'x'],
        };

        DB::table($table)->insert([
            'tenant_id' => $tenant->id,
            'number' => $number,
            'date' => now()->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
            ...$columns,
        ]);
    }
}
