<?php

namespace Tests\Feature\Accounting;

use App\Exceptions\MissingGlAccountException;
use App\Models\ChartOfAccount;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Posting\GLAccountResolver;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** P1-01 */
class GlAccountResolutionTest extends TestCase
{
    use \Tests\Concerns\AssertsBooksBalance;
    use RefreshDatabase;

    private Tenant $tenant;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $this->user = User::factory()->create([
            'is_super_admin' => true,
            'current_tenant_id' => $this->tenant->id,
        ]);
        $this->user->tenants()->attach($this->tenant->id, ['is_active' => true]);
        TenantContext::setTenant($this->tenant);
        $this->actingAs($this->user);
    }

    public function test_new_tenant_gets_gl_settings_for_its_chart(): void
    {
        $this->assertSame([
            'ar_account' => '1110',
            'ap_account' => '2101',
            'sales_account' => '4100',
            'tax_payable' => '2110',
            'inventory' => '1120',
            'cogs_account' => '5100',
            'sales_returns_account' => '4900',
        ], $this->tenant->fresh()->settings['gl']);
    }

    public function test_posting_an_invoice_on_the_observer_chart_debits_1110_and_credits_sst_to_2110(): void
    {
        $invoice = $this->draftInvoice();

        $this->post(route('sales.invoices.post', $invoice))->assertSessionHasNoErrors();

        $this->assertSame('posted', $invoice->fresh()->status);
        $this->assertSame([
            ['1110', 'debit', '106.00'],
            ['2110', 'credit', '6.00'],
            ['4100', 'credit', '100.00'],
        ], $this->postedLines($invoice));
    }

    public function test_subtype_fallback_is_used_when_a_role_is_not_mapped(): void
    {
        $this->setGl([]);

        $this->assertSame($this->accountId('1110'), app(GLAccountResolver::class)->getAccountId('ar_account'));
        $this->assertSame($this->accountId('2110'), app(GLAccountResolver::class)->getAccountId('tax_payable'));
        $this->assertSame($this->accountId('2101'), app(GLAccountResolver::class)->getAccountId('ap_account'));
    }

    public function test_missing_account_fails_loudly_and_leaves_the_invoice_draft(): void
    {
        $this->setGl([]);
        ChartOfAccount::where('subtype', 'receivable')->update(['is_active' => false]);
        $invoice = $this->draftInvoice();

        $this->from(route('sales.invoices.index'))
            ->post(route('sales.invoices.post', $invoice))
            ->assertRedirect(route('sales.invoices.index'))
            ->assertSessionHas('error', fn ($message) => str_contains($message, 'Akaun GL'));

        $this->assertSame('draft', $invoice->fresh()->status);
        $this->assertSame(0, JournalEntry::count());
    }

    public function test_resolver_throws_for_unmapped_role_without_subtype_fallback(): void
    {
        $this->expectException(MissingGlAccountException::class);

        app(GLAccountResolver::class)->getAccountId('tax_input');
    }

    public function test_saving_tax_payable_in_company_settings_changes_the_next_posting(): void
    {
        $this->patch(route('companies.update', $this->tenant), $this->companyForm([
            'gl_settings' => ['tax_payable' => '2111'],
        ]))->assertSessionHasNoErrors()->assertRedirect(route('companies.index'));

        $gl = $this->tenant->fresh()->settings['gl'];
        $this->assertSame('2111', $gl['tax_payable']);
        $this->assertSame('1110', $gl['ar_account'], 'roles not sent by the form are kept');

        $this->actingAs($this->user->fresh());
        TenantContext::setTenant($this->tenant->fresh());
        $invoice = $this->draftInvoice();
        $this->post(route('sales.invoices.post', $invoice))->assertSessionHasNoErrors();

        $this->assertContains(['2111', 'credit', '6.00'], $this->postedLines($invoice));
    }

    public function test_company_settings_reject_an_account_code_from_another_tenant(): void
    {
        $this->patch(route('companies.update', $this->tenant), $this->companyForm([
            'gl_settings' => ['ar_account' => '9999'],
        ]))->assertSessionHasErrors('gl_settings.ar_account');
    }

    public function test_backfill_fixes_legacy_defaults_on_the_observer_chart(): void
    {
        // What the old Settings page saved: AR 1200 (Fixed Assets here), SST under the wrong key.
        $this->setGl(['ar_account' => '1200', 'sales_account' => '4100', 'tax_account' => '2102']);

        $this->runBackfill();

        $this->assertEquals([
            'ar_account' => '1110',
            'sales_account' => '4100',
            'tax_payable' => '2110',
            'ap_account' => '2101',
            'inventory' => '1120',
            'cogs_account' => '5100',
        ], $this->tenant->fresh()->settings['gl']);
    }

    public function test_backfill_keeps_a_valid_user_choice(): void
    {
        $this->setGl(['tax_payable' => '2111']);

        $this->runBackfill();

        $this->assertSame('2111', $this->tenant->fresh()->settings['gl']['tax_payable']);
    }

    public function test_backfill_maps_the_legacy_seeder_chart_and_posts_to_1200_and_2102(): void
    {
        $this->useLegacySeederChart();

        $this->runBackfill();

        $gl = $this->tenant->fresh()->settings['gl'];
        $this->assertSame('1200', $gl['ar_account']);
        $this->assertSame('2102', $gl['tax_payable']);
        $this->assertSame('2101', $gl['ap_account']);
        $this->assertSame('4001', $gl['sales_account']);

        TenantContext::setTenant($this->tenant->fresh());
        $invoice = $this->draftInvoice();
        $this->post(route('sales.invoices.post', $invoice))->assertSessionHasNoErrors();

        $this->assertSame([
            ['1200', 'debit', '106.00'],
            ['2102', 'credit', '6.00'],
            ['4001', 'credit', '100.00'],
        ], $this->postedLines($invoice));
    }

    private function companyForm(array $overrides): array
    {
        return array_merge([
            'name' => $this->tenant->name,
            'email' => null, 'phone' => null, 'ssm_number' => null, 'sst_number' => null, 'website' => null,
        ], $overrides);
    }

    private function draftInvoice(): Invoice
    {
        return Invoice::factory()->create([
            'tenant_id' => $this->tenant->id,
            'status' => 'draft',
            'subtotal' => 100,
            'tax_amount' => 6,
            'total' => 106,
        ]);
    }

    /** @return list<array{string, string, string}> sorted [code, type, amount] */
    private function postedLines(Invoice $invoice): array
    {
        return DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->join('chart_of_accounts', 'chart_of_accounts.id', '=', 'journal_lines.account_id')
            ->where('journal_entries.reference_type', Invoice::class)
            ->where('journal_entries.reference_id', $invoice->id)
            ->orderBy('chart_of_accounts.code')
            ->get(['chart_of_accounts.code', 'journal_lines.type', 'journal_lines.amount'])
            ->map(fn ($l) => [(string) $l->code, $l->type, number_format((float) $l->amount, 2, '.', '')])
            ->all();
    }

    private function setGl(array $gl): void
    {
        $settings = $this->tenant->settings ?? [];
        $settings['gl'] = $gl;
        $this->tenant->forceFill(['settings' => $settings])->saveQuietly();
        TenantContext::setTenant($this->tenant->fresh());
    }

    private function accountId(string $code): int
    {
        return ChartOfAccount::where('code', $code)->value('id');
    }

    private function runBackfill(): void
    {
        $migration = require database_path('migrations/2026_12_11_000001_backfill_tenant_gl_settings.php');
        $migration->up();
    }

    /** Replace the observer chart with the old ChartOfAccountSeeder layout and drop the GL map. */
    private function useLegacySeederChart(): void
    {
        DB::table('chart_of_accounts')->where('tenant_id', $this->tenant->id)->delete();

        foreach ([
            ['1200', 'Accounts Receivable', 'asset', 'current_asset'],
            ['1300', 'Inventory', 'asset', 'current_asset'],
            ['2101', 'Accounts Payable', 'liability', 'current_liability'],
            ['2102', 'SST Payable', 'liability', 'current_liability'],
            ['4001', 'Sales - Goods', 'income', 'revenue'],
            ['4002', 'Sales - Services', 'income', 'revenue'],
            ['5001', 'Cost of Goods Sold', 'cogs', 'cogs'],
        ] as [$code, $name, $type, $subtype]) {
            ChartOfAccount::create([
                'tenant_id' => $this->tenant->id, 'code' => $code, 'name' => $name,
                'type' => $type, 'subtype' => $subtype, 'is_active' => true,
            ]);
        }

        $this->setGl([]);
        $settings = $this->tenant->settings;
        unset($settings['gl']);
        $this->tenant->forceFill(['settings' => $settings])->saveQuietly();
    }
}
