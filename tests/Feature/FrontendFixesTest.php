<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\ChartOfAccount;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Receipt;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AuditTrailService;
use App\Services\TenantContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenantMembers;
use Tests\TestCase;

/** P4-01 */
class FrontendFixesTest extends TestCase
{
    use CreatesTenantMembers;
    use RefreshDatabase;
    use \Tests\Concerns\AssertsBooksBalance;

    private Tenant $tenant;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->tenant = Tenant::factory()->create();
        $this->owner = $this->memberWithRole($this->tenant, 'owner');
        TenantContext::setTenant($this->tenant);
    }

    private function bankEntry(BankAccount $bank, string $date, string $type, float $amount, string $number): void
    {
        $entry = JournalEntry::factory()->create([
            'tenant_id' => $this->tenant->id, 'number' => $number, 'date' => $date, 'status' => 'posted',
            'description' => "Entry {$number}",
        ]);
        JournalLine::create(['journal_entry_id' => $entry->id, 'account_id' => $bank->account_id, 'type' => $type, 'amount' => $amount]);
        // Balancing side, so the books-balance invariant holds.
        JournalLine::create(['journal_entry_id' => $entry->id, 'account_id' => ChartOfAccount::where('type', 'equity')->value('id'),
            'type' => $type === 'debit' ? 'credit' : 'debit', 'amount' => $amount]);
    }

    public function test_bank_statement_page_shows_lines_with_running_balance(): void
    {
        $bank = BankAccount::factory()->create([
            'tenant_id' => $this->tenant->id,
            'account_id' => ChartOfAccount::where('type', 'asset')->firstOrFail()->id,
        ]);
        $this->bankEntry($bank, '2026-11-20', 'debit', 1000, 'JE-OPEN');   // before the period → opening
        $this->bankEntry($bank, '2026-12-05', 'debit', 250, 'JE-A');
        $this->bankEntry($bank, '2026-12-02', 'credit', 100, 'JE-B');      // earlier date, entered later

        $this->actingAs($this->owner)
            ->get(route('accounting.bank-accounts.statement', [$bank, 'start_date' => '2026-12-01', 'end_date' => '2026-12-31']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Accounting/BankAccounts/Statement')
                ->where('summary.opening_balance', fn ($v) => (float) $v === 1000.0)
                ->where('summary.closing_balance', fn ($v) => (float) $v === 1150.0)
                ->where('summary.lines.0.number', 'JE-B')
                ->where('summary.lines.0.balance', fn ($v) => (float) $v === 900.0)
                ->where('summary.lines.1.number', 'JE-A')
                ->where('summary.lines.1.balance', fn ($v) => (float) $v === 1150.0));
    }

    public function test_missing_report_pages_now_render(): void
    {
        foreach (['ap-aging' => 'Reports/APAging', 'inventory-valuation' => 'Reports/InventoryValuation', 'audit-trail' => 'Reports/AuditTrail'] as $route => $component) {
            $this->actingAs($this->owner)->get(route("reports.{$route}"))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page->component($component));
        }
    }

    public function test_audit_trail_uses_real_numbers_and_the_creator(): void
    {
        $this->actingAs($this->owner);
        $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
        $invoice = Invoice::factory()->create(['tenant_id' => $this->tenant->id, 'customer_id' => $customer->id, 'number' => 'INV-77', 'total' => 55]);

        $report = app(AuditTrailService::class)->getAuditTrail(Carbon::today(), Carbon::today(), 'sales');

        $this->assertSame(1, $report['total_count']);
        $this->assertSame('INV-77', $report['activities'][0]['reference']);
        $this->assertSame($this->owner->name, $report['activities'][0]['user']);
        $this->assertEquals(55, $report['activities'][0]['amount']);
        $this->assertSame($invoice->id, Invoice::where('number', 'INV-77')->value('id'));
    }

    public function test_receipt_page_has_its_number_and_creator(): void
    {
        $this->actingAs($this->owner);
        $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
        $bank = BankAccount::factory()->create([
            'tenant_id' => $this->tenant->id,
            'account_id' => ChartOfAccount::where('type', 'asset')->firstOrFail()->id,
        ]);
        $receipt = Receipt::create([
            'tenant_id' => $this->tenant->id, 'customer_id' => $customer->id, 'bank_account_id' => $bank->id,
            'number' => 'RCP-0009', 'date' => now()->toDateString(), 'amount' => 10, 'payment_method' => 'Cash',
            'reference_number' => 'BANK-REF-1',
        ]);

        $this->get(route('sales.receipts.show', $receipt))
            ->assertInertia(fn (Assert $page) => $page
                ->where('receipt.number', 'RCP-0009')
                ->where('receipt.reference_number', 'BANK-REF-1')
                ->where('receipt.creator.name', $this->owner->name));
    }
}
