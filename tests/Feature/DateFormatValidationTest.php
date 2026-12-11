<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\ChartOfAccount;
use App\Models\Invoice;
use App\Models\Receipt;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** P1-08 */
class DateFormatValidationTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        TenantContext::setTenant($this->tenant);
        $user = User::factory()->create(['is_super_admin' => true, 'current_tenant_id' => $this->tenant->id]);
        $user->tenants()->attach($this->tenant->id, ['is_active' => true]);
        $this->actingAs($user);
    }

    public function test_a_local_calendar_date_is_stored_as_sent(): void
    {
        $this->post(route('sales.receipts.store'), $this->receipt('2026-12-11'))->assertSessionHasNoErrors();

        $this->assertSame('2026-12-11', Receipt::firstOrFail()->date->toDateString());
    }

    public function test_a_utc_iso_timestamp_is_rejected(): void
    {
        // What a JS Date for 11 Dec 00:30 MYT serialised to: it would have been stored as 10 Dec.
        $this->post(route('sales.receipts.store'), $this->receipt('2026-12-10T16:30:00.000Z'))
            ->assertSessionHasErrors('date');

        $this->assertSame(0, Receipt::count());
    }

    public function test_purchase_invoice_dates_must_be_y_m_d(): void
    {
        $this->post(route('purchase.invoices.store'), [
            'supplier_id' => \App\Models\Supplier::factory()->create(['tenant_id' => $this->tenant->id])->id,
            'reference_number' => 'SUP-1',
            'date' => '2026-12-10T16:30:00.000Z',
            'due_date' => '2027-01-09T16:30:00.000Z',
            'items' => [['description' => 'x', 'quantity' => 1, 'unit_price' => 10]],
        ])->assertSessionHasErrors(['date', 'due_date']);
    }

    public function test_report_command_lists_documents_dated_the_day_before_creation(): void
    {
        $shifted = Invoice::factory()->create(['tenant_id' => $this->tenant->id, 'number' => 'INV-SHIFT', 'date' => '2026-12-10']);
        $ok = Invoice::factory()->create(['tenant_id' => $this->tenant->id, 'number' => 'INV-OK', 'date' => '2026-12-11']);
        DB::table('invoices')->whereIn('id', [$shifted->id, $ok->id])->update(['created_at' => '2026-12-11 07:30:00']);
        $before = DB::table('invoices')->orderBy('id')->get(['id', 'date'])->toJson();

        $this->artisan('documents:report-date-shift', ['--tenant' => $this->tenant->id])
            ->expectsOutputToContain('INV-SHIFT')
            ->doesntExpectOutputToContain('INV-OK')
            ->expectsOutputToContain('1 candidate document(s)')
            ->assertSuccessful();

        $this->assertSame($before, DB::table('invoices')->orderBy('id')->get(['id', 'date'])->toJson(), 'report only');
    }

    private function receipt(string $date): array
    {
        $invoice = Invoice::factory()->create([
            'tenant_id' => $this->tenant->id, 'status' => 'posted',
            'total' => 100, 'outstanding_amount' => 100, 'paid_amount' => 0,
        ]);
        $bank = BankAccount::factory()->create([
            'tenant_id' => $this->tenant->id,
            'account_id' => ChartOfAccount::where('code', '1102')->value('id'),
        ]);

        return [
            'customer_id' => $invoice->customer_id,
            'bank_account_id' => $bank->id,
            'date' => $date,
            'payment_method' => 'Cash',
            'amount' => 100,
            'allocations' => [['invoice_id' => $invoice->id, 'amount' => 100]],
        ];
    }
}
