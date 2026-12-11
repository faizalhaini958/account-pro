<?php

namespace Tests\Unit\Services;

use App\Models\CreditNote;
use App\Models\Customer;
use App\Models\Tenant;
use App\Services\NumberingService;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** P2-01 */
class NumberingServiceTest extends TestCase
{
    use RefreshDatabase;

    private NumberingService $numbering;

    protected function setUp(): void
    {
        parent::setUp();

        $this->numbering = app(NumberingService::class);
        TenantContext::setTenant(Tenant::factory()->create());
    }

    public function test_sequence_survives_a_soft_delete(): void
    {
        $year = now()->format('Y');
        $first = $this->creditNote();
        $this->creditNote();
        $this->assertSame("CN-{$year}-0001", $first->number);

        $first->delete();

        $this->assertSame("CN-{$year}-0003", $this->creditNote()->number);
    }

    public function test_starts_after_the_highest_existing_number_including_soft_deleted(): void
    {
        $tenant = TenantContext::getTenant();
        DB::table('expenses')->insert([
            ['tenant_id' => $tenant->id, 'number' => 'EXP-00041', 'date' => '2026-01-01', 'description' => 'x', 'amount' => 1, 'payment_method' => 'cash', 'deleted_at' => now()],
            ['tenant_id' => $tenant->id, 'number' => 'EXP-00007', 'date' => '2026-01-01', 'description' => 'x', 'amount' => 1, 'payment_method' => 'cash', 'deleted_at' => null],
        ]);

        $this->assertSame('EXP-00042', $this->numbering->next('expense'));
        $this->assertSame('EXP-00043', $this->numbering->next('expense'));
    }

    public function test_tenants_have_independent_sequences(): void
    {
        $this->assertSame('BILL-00001', $this->numbering->next('purchase_invoice'));
        $this->assertSame('BILL-00002', $this->numbering->next('purchase_invoice'));

        TenantContext::setTenant(Tenant::factory()->create());

        $this->assertSame('BILL-00001', $this->numbering->next('purchase_invoice'));
    }

    public function test_nested_transactions_get_distinct_numbers(): void
    {
        $numbers = DB::transaction(fn () => [
            $this->numbering->next('journal'),
            DB::transaction(fn () => $this->numbering->next('journal')),
        ]);

        $this->assertSame(['JE-00001', 'JE-00002'], $numbers);
    }

    public function test_a_rolled_back_insert_does_not_consume_a_number(): void
    {
        try {
            DB::transaction(function () {
                $this->numbering->next('supplier_payment');
                throw new \RuntimeException('insert failed');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame('PV-00001', $this->numbering->next('supplier_payment'));
    }

    public function test_manual_journals_and_system_postings_share_the_je_sequence(): void
    {
        $tenant = TenantContext::getTenant();
        DB::table('journal_entries')->insert(['tenant_id' => $tenant->id, 'number' => 'JE-00010', 'date' => '2026-01-01', 'status' => 'posted']);

        $this->assertSame('JE-00011', $this->numbering->next('journal'));
    }

    public function test_cash_sales_and_cash_expenses_are_numbered_separately(): void
    {
        $today = now()->format('Ymd');

        $this->assertSame("CS-{$today}-0001", $this->numbering->next('cash_sale'));
        $this->assertSame("CE-{$today}-0001", $this->numbering->next('cash_expense'));
        $this->assertSame("CS-{$today}-0002", $this->numbering->next('cash_sale'));
    }

    public function test_unknown_type_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->numbering->next('nope');
    }

    private function creditNote(): CreditNote
    {
        return DB::transaction(fn () => CreditNote::create([
            'tenant_id' => TenantContext::getTenantId(),
            'customer_id' => Customer::factory()->create(['tenant_id' => TenantContext::getTenantId()])->id,
            'number' => $this->numbering->next('credit_note'),
            'date' => '2026-12-11',
        ]));
    }
}
