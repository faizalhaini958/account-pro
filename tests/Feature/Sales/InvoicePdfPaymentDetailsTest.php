<?php

namespace Tests\Feature\Sales;

use App\Models\BankAccount;
use App\Models\ChartOfAccount;
use App\Models\Invoice;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** G0-01: invoices print the company's own bank account, never a placeholder. */
class InvoicePdfPaymentDetailsTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create(['name' => 'Kedai Contoh Sdn Bhd']);
        TenantContext::setTenant($this->tenant);
        $user = User::factory()->create(['is_super_admin' => true, 'current_tenant_id' => $this->tenant->id]);
        $user->tenants()->attach($this->tenant->id, ['is_active' => true]);
        $this->actingAs($user);
    }

    public function test_flagged_account_is_printed_and_the_placeholder_is_gone(): void
    {
        $this->bank(['bank_name' => 'CIMB Bank', 'account_number' => '8001234567', 'show_on_documents' => true]);

        $html = $this->renderInvoice();

        $this->assertStringContainsString('Payment Details', $html);
        $this->assertStringContainsString('CIMB Bank', $html);
        $this->assertStringContainsString('8001234567', $html);
        $this->assertStringContainsString('Kedai Contoh Sdn Bhd', $html);
        $this->assertStringNotContainsString('1234567890', $html);
        $this->assertStringNotContainsString('Maybank', $html);
    }

    public function test_nothing_is_printed_when_no_account_is_flagged(): void
    {
        $this->bank(['show_on_documents' => false]);

        $html = $this->renderInvoice();

        $this->assertStringNotContainsString('Payment Details', $html);
        $this->assertStringNotContainsString('1234567890', $html);
    }

    public function test_inactive_and_other_company_accounts_are_not_printed(): void
    {
        $this->bank(['account_number' => '111222333', 'show_on_documents' => true, 'is_active' => false]);

        $other = Tenant::factory()->create();
        BankAccount::withoutGlobalScope('tenant')->create([
            'tenant_id' => $other->id,
            'account_id' => ChartOfAccount::withoutGlobalScope('tenant')->where('tenant_id', $other->id)->value('id')
                ?? ChartOfAccount::factory()->create(['tenant_id' => $other->id])->id,
            'name' => 'Other',
            'bank_name' => 'Other Bank',
            'account_number' => '999888777',
            'show_on_documents' => true,
        ]);

        $html = $this->renderInvoice();

        $this->assertStringNotContainsString('111222333', $html);
        $this->assertStringNotContainsString('999888777', $html);
        $this->assertStringNotContainsString('Payment Details', $html);
    }

    public function test_account_holder_name_overrides_the_company_name(): void
    {
        $this->bank(['show_on_documents' => true, 'account_holder_name' => 'Ali bin Abu (Kedai Contoh)']);

        $this->assertStringContainsString('Ali bin Abu (Kedai Contoh)', $this->renderInvoice());
    }

    public function test_pdf_download_still_works(): void
    {
        $this->bank(['show_on_documents' => true]);
        $invoice = $this->invoice();

        $this->get(route('sales.invoices.pdf', $invoice))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
    }

    public function test_create_and_update_save_the_flag_and_holder_name(): void
    {
        $glId = ChartOfAccount::where('code', '1102')->value('id');

        $this->post(route('accounting.bank-accounts.store'), [
            'name' => 'Main',
            'bank_name' => 'RHB Bank',
            'account_number' => '2123456789',
            'chart_of_account_id' => $glId,
            'show_on_documents' => true,
            'account_holder_name' => 'Kedai Contoh',
        ])->assertSessionHasNoErrors();

        $account = BankAccount::where('account_number', '2123456789')->firstOrFail();
        $this->assertTrue($account->show_on_documents);
        $this->assertSame('Kedai Contoh', $account->account_holder_name);

        // An older client that doesn't send the new fields keeps them.
        $this->put(route('accounting.bank-accounts.update', $account), [
            'name' => 'Main renamed',
            'bank_name' => 'RHB Bank',
            'account_number' => '2123456789',
            'chart_of_account_id' => $glId,
            'is_active' => true,
        ])->assertSessionHasNoErrors();

        $account->refresh();
        $this->assertTrue($account->show_on_documents);
        $this->assertSame('Kedai Contoh', $account->account_holder_name);

        $this->put(route('accounting.bank-accounts.update', $account), [
            'name' => 'Main renamed',
            'bank_name' => 'RHB Bank',
            'account_number' => '2123456789',
            'chart_of_account_id' => $glId,
            'is_active' => true,
            'show_on_documents' => false,
            'account_holder_name' => null,
        ])->assertSessionHasNoErrors();

        $account->refresh();
        $this->assertFalse($account->show_on_documents);
        $this->assertNull($account->account_holder_name);
    }

    public function test_backfill_flags_the_only_real_bank_account_of_a_company(): void
    {
        $only = $this->bank(['name' => 'Current Account', 'bank_name' => 'Maybank']);
        $this->bank(['name' => 'Petty Cash', 'bank_name' => 'Cash in hand']);

        $two = Tenant::factory()->create();
        $a = $this->bankFor($two, ['name' => 'Maybank Current']);
        $b = $this->bankFor($two, ['name' => 'CIMB Savings']);

        DB::table('bank_accounts')->update(['show_on_documents' => false]);

        $migration = require database_path('migrations/2026_12_15_000004_add_document_display_to_bank_accounts.php');
        $this->assertSame(1, $migration->backfill());

        $this->assertTrue($only->fresh()->show_on_documents);
        $this->assertFalse($a->fresh()->show_on_documents);
        $this->assertFalse($b->fresh()->show_on_documents);

        // Re-running changes nothing.
        $this->assertSame(0, $migration->backfill());
    }

    private function bank(array $attributes = []): BankAccount
    {
        return $this->bankFor($this->tenant, $attributes);
    }

    private function bankFor(Tenant $tenant, array $attributes): BankAccount
    {
        $glId = ChartOfAccount::withoutGlobalScope('tenant')->where('tenant_id', $tenant->id)->where('code', '1102')->value('id')
            ?? ChartOfAccount::factory()->create(['tenant_id' => $tenant->id])->id;

        return BankAccount::withoutGlobalScope('tenant')->create(array_merge([
            'tenant_id' => $tenant->id,
            'account_id' => $glId,
            'name' => 'Bank '.uniqid(),
            'bank_name' => 'Public Bank',
            'account_number' => (string) random_int(3000000000, 3999999999),
            'is_active' => true,
        ], $attributes));
    }

    private function invoice(): Invoice
    {
        return Invoice::factory()->create([
            'tenant_id' => $this->tenant->id,
            'status' => 'posted',
            'subtotal' => 100,
            'tax_amount' => 0,
            'total' => 100,
            'outstanding_amount' => 100,
        ]);
    }

    private function renderInvoice(): string
    {
        $invoice = $this->invoice()->load(['customer', 'items', 'tenant']);

        return view('pdf.invoice', ['invoice' => $invoice, 'tenant' => $invoice->tenant])->render();
    }
}
