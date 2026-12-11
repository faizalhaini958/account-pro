<?php

namespace Tests\Feature\Accounting;

use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\ChartOfAccount;
use App\Models\JournalEntry;
use App\Models\OpeningBalance;
use App\Models\Tenant;
use App\Models\User;
use App\Services\BankReconciliationService;
use App\Services\OpeningBalanceService;
use App\Services\ReportService;
use App\Services\TenantContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** P2-14: opening balances are one posted journal entry per tenant, balanced against 3900. */
class OpeningBalanceTest extends TestCase
{
    use \Tests\Concerns\AssertsBooksBalance;
    use RefreshDatabase;

    private Tenant $tenant;

    private User $user;

    private int $startedAt;

    protected function setUp(): void
    {
        parent::setUp();

        $this->startedAt = time();
        $this->tenant = Tenant::factory()->create(['financial_year_start' => '2026-01-01']);
        TenantContext::setTenant($this->tenant);
        $this->user = User::factory()->create(['is_super_admin' => true, 'current_tenant_id' => $this->tenant->id]);
        $this->user->tenants()->attach($this->tenant->id, ['is_active' => true]);
        $this->actingAs($this->user);
    }

    protected function tearDown(): void
    {
        $this->checkBooksBalance();

        foreach (glob(storage_path('app/repairs/post-opening-balances-*.json')) ?: [] as $file) {
            if (filemtime($file) >= $this->startedAt) {
                @unlink($file);
            }
        }

        parent::tearDown();
    }

    public function test_bank_opening_balance_shows_in_trial_balance_balance_sheet_bank_balance_and_cashbook(): void
    {
        $bank = $this->createBank(1000);

        $entries = $this->openingEntries();
        $this->assertCount(1, $entries);
        $entry = $entries->first();
        $this->assertSame('posted', $entry->status);
        $this->assertTrue($entry->is_system_generated);
        $this->assertSame('2025-12-31', $entry->date->toDateString(), 'day before the financial year start');

        $tb = $this->trialBalance();
        $this->assertEquals(1000, $tb['1102']['debit']);
        $this->assertEquals(1000, $tb['3900']['credit']);

        $bs = app(ReportService::class)->balanceSheet(Carbon::parse('2026-12-31'));
        $this->assertTrue($bs['balanced']);
        $this->assertEquals(1000, collect($bs['assets']['accounts'])->firstWhere('account_code', '1102')['amount']);
        $this->assertEquals(1000, collect($bs['equity']['accounts'])->firstWhere('account_code', '3900')['amount']);

        $balances = app(BankReconciliationService::class);
        $this->assertEquals(1000, $balances->getBalance($bank));
        $statement = $balances->getStatementSummary($bank, Carbon::parse('2026-01-01'), Carbon::parse('2026-01-31'));
        $this->assertEquals(1000, $statement['opening_balance']);
        $this->assertEquals(1000, $statement['closing_balance']);

        $this->get(route('accounting.cashbook', ['account_id' => $bank->account_id, 'start_date' => '2026-01-01', 'end_date' => '2026-01-31']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('ledger.opening_balance', fn ($v) => round((float) $v, 2) === 1000.0)
                ->etc());

        $this->get(route('accounting.bank-accounts.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('bankAccounts.0.balance', fn ($v) => round((float) $v, 2) === 1000.0)
                ->etc());
    }

    public function test_changing_the_opening_balance_leaves_exactly_one_effective_opening(): void
    {
        $bank = $this->createBank(1000);
        $first = $this->openingEntries()->first();

        $this->updateBank($bank, 1500);

        $entries = $this->openingEntries();
        $this->assertCount(3, $entries, 'original + reversal + new');
        $this->assertTrue($entries->every(fn ($e) => $e->status === 'posted'));
        $reversal = $entries->firstWhere('reference_number', 'REV-'.$first->number);
        $this->assertNotNull($reversal);
        $this->assertSame('2025-12-31', $reversal->date->toDateString(), 'reversal is dated with the entry it reverses');
        $this->assertSame(1, OpeningBalance::whereNull('reversed_at')->count());

        // Net 1,500 at every date: on the opening date itself and today.
        foreach (['2025-12-31', '2026-12-31'] as $date) {
            $tb = $this->trialBalance($date);
            $this->assertEquals(1500, $tb['1102']['debit'], $date);
            $this->assertEquals(1500, $tb['3900']['credit'], $date);
        }
        $this->assertEquals(1500, app(BankReconciliationService::class)->getBalance($bank));

        // Saving without changing the opening balance posts nothing.
        $this->put(route('accounting.bank-accounts.update', $bank), $this->bankPayload($bank, 1500, ['name' => 'Renamed']))
            ->assertSessionHasNoErrors();
        $this->assertCount(3, $this->openingEntries());

        // Clearing it reverses the opening and leaves nothing active.
        $this->updateBank($bank, 0);
        $this->assertCount(4, $this->openingEntries());
        $this->assertSame(0, OpeningBalance::whereNull('reversed_at')->count());
        $this->assertArrayNotHasKey('1102', $this->trialBalance());
        $this->assertArrayNotHasKey('3900', $this->trialBalance());
    }

    public function test_coa_opening_balances_on_asset_and_liability_share_one_entry(): void
    {
        $equipment = $this->account('1202');
        $loan = $this->account('2201');

        $this->put(route('accounting.coa.update', $equipment), $this->coaPayload($equipment, ['opening_balance' => '5000', 'opening_balance_type' => 'debit']))
            ->assertSessionHasNoErrors();
        // No side given: a liability defaults to credit.
        $this->put(route('accounting.coa.update', $loan), $this->coaPayload($loan, ['opening_balance' => '3000']))
            ->assertSessionHasNoErrors();

        $this->assertSame('credit', $loan->fresh()->opening_balance_type);
        $this->assertSame(1, OpeningBalance::whereNull('reversed_at')->count());

        $tb = $this->trialBalance();
        $this->assertEquals(5000, $tb['1202']['debit']);
        $this->assertEquals(3000, $tb['2201']['credit']);
        $this->assertEquals(2000, $tb['3900']['credit']);

        $bs = app(ReportService::class)->balanceSheet(Carbon::parse('2026-12-31'));
        $this->assertTrue($bs['balanced']);
        $this->assertEquals(3000, collect($bs['liabilities']['accounts'])->firstWhere('account_code', '2201')['amount']);
        $this->assertEquals(2000, collect($bs['equity']['accounts'])->firstWhere('account_code', '3900')['amount']);

        $active = OpeningBalance::whereNull('reversed_at')->first();
        $this->assertCount(3, $active->journalEntry->lines);
    }

    public function test_bank_opening_wins_over_the_coa_field_of_the_same_gl_account(): void
    {
        $gl = $this->account('1102');
        // Legacy data with both fields set on the same GL account.
        DB::table('chart_of_accounts')->where('id', $gl->id)->update(['opening_balance' => 800, 'opening_balance_type' => 'debit']);
        BankAccount::create(['name' => 'Main', 'bank_name' => 'Maybank', 'account_number' => '1', 'account_id' => $gl->id, 'opening_balance' => 1000]);
        BankAccount::create(['name' => 'Second', 'bank_name' => 'CIMB', 'account_number' => '2', 'account_id' => $gl->id, 'opening_balance' => 250]);

        DB::transaction(fn () => app(OpeningBalanceService::class)->rebuild());

        $tb = $this->trialBalance();
        $this->assertEquals(1250, $tb['1102']['debit'], 'bank accounts on one GL account add up; the CoA field is ignored');
        $this->assertEquals(1250, $tb['3900']['credit']);

        // The forms refuse to set both.
        $this->put(route('accounting.coa.update', $gl), $this->coaPayload($gl->fresh(), ['opening_balance' => '900', 'opening_balance_type' => 'debit']))
            ->assertSessionHasErrors('opening_balance');
    }

    public function test_opening_balance_is_rejected_on_3900_and_income_accounts(): void
    {
        foreach (['3900', '4100'] as $code) {
            $account = $this->account($code);
            $this->put(route('accounting.coa.update', $account), $this->coaPayload($account, ['opening_balance' => '100', 'opening_balance_type' => 'credit']))
                ->assertSessionHasErrors('opening_balance');
        }

        $this->assertCount(0, $this->openingEntries());

        // A GL account with its own CoA opening cannot also take one from a bank account.
        $savings = $this->account('1103');
        $this->put(route('accounting.coa.update', $savings), $this->coaPayload($savings, ['opening_balance' => '500', 'opening_balance_type' => 'debit']))
            ->assertSessionHasNoErrors();
        $this->post(route('accounting.bank-accounts.store'), [
            'name' => 'Savings', 'bank_name' => 'CIMB', 'account_number' => '9', 'chart_of_account_id' => $savings->id, 'opening_balance' => 200,
        ])->assertSessionHasErrors('opening_balance');
        $this->assertSame(0, BankAccount::count());
        $this->assertEquals(500, $this->trialBalance()['1103']['debit']);
    }

    public function test_opening_date_falls_back_to_the_earliest_entry(): void
    {
        $this->tenant->update(['financial_year_start' => null]);
        TenantContext::setTenant($this->tenant->fresh());
        $this->manualEntry('2025-03-10');

        $this->createBank(100);
        $this->assertSame('2025-03-09', $this->openingEntries()->first()->date->toDateString());

        // An entry dated before the financial year start also moves the opening earlier.
        $this->tenant->update(['financial_year_start' => '2026-01-01']);
        TenantContext::setTenant($this->tenant->fresh());
        $this->assertSame('2025-03-09', app(OpeningBalanceService::class)->openingDate()->toDateString());
    }

    public function test_command_dry_run_changes_nothing_and_apply_posts_once(): void
    {
        // Legacy rows written before P2-14 (no opening entry).
        BankAccount::create(['name' => 'Main', 'bank_name' => 'Maybank', 'account_number' => '1', 'account_id' => $this->account('1102')->id, 'opening_balance' => 1000]);
        DB::table('chart_of_accounts')->where('id', $this->account('2201')->id)->update(['opening_balance' => 400, 'opening_balance_type' => 'credit']);
        $other = Tenant::factory()->create();
        $auditBefore = AuditLog::withoutGlobalScopes()->count();

        $this->artisan('accounting:post-opening-balances')->assertSuccessful();

        $this->assertSame(0, JournalEntry::withoutGlobalScopes()->count());
        $this->assertSame(0, OpeningBalance::withoutGlobalScopes()->count());
        $this->assertSame($auditBefore, AuditLog::withoutGlobalScopes()->count());

        $this->artisan('accounting:post-opening-balances', ['--apply' => true])->assertSuccessful();
        $this->artisan('accounting:post-opening-balances', ['--apply' => true])->assertSuccessful();

        TenantContext::setTenant($this->tenant);
        $this->assertCount(1, $this->openingEntries());
        $tb = $this->trialBalance();
        $this->assertEquals(1000, $tb['1102']['debit']);
        $this->assertEquals(400, $tb['2201']['credit']);
        $this->assertEquals(600, $tb['3900']['credit']);
        $this->assertSame(1, AuditLog::where('action', 'opening_balances_posted')->count());
        $this->assertSame(0, OpeningBalance::withoutGlobalScopes()->where('tenant_id', $other->id)->count());
        $this->assertNotEmpty(glob(storage_path('app/repairs/post-opening-balances-*.json')));
    }

    public function test_command_respects_the_tenant_option(): void
    {
        BankAccount::create(['name' => 'Main', 'bank_name' => 'Maybank', 'account_number' => '1', 'account_id' => $this->account('1102')->id, 'opening_balance' => 1000]);
        $other = Tenant::factory()->create();

        $this->artisan('accounting:post-opening-balances', ['--apply' => true, '--tenant' => $other->id])->assertSuccessful();
        $this->assertSame(0, OpeningBalance::withoutGlobalScopes()->count());

        $this->artisan('accounting:post-opening-balances', ['--apply' => true, '--tenant' => $this->tenant->id])->assertSuccessful();
        $this->assertSame(1, OpeningBalance::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->count());
    }

    private function createBank(float $opening): BankAccount
    {
        $this->post(route('accounting.bank-accounts.store'), [
            'name' => 'Main Account',
            'bank_name' => 'Maybank',
            'account_number' => '1234567890',
            'chart_of_account_id' => $this->account('1102')->id,
            'opening_balance' => $opening,
            'is_active' => true,
        ])->assertSessionHasNoErrors()->assertRedirect();

        return BankAccount::latest('id')->firstOrFail();
    }

    private function updateBank(BankAccount $bank, float $opening): void
    {
        $this->put(route('accounting.bank-accounts.update', $bank), $this->bankPayload($bank, $opening))
            ->assertSessionHasNoErrors()
            ->assertRedirect();
    }

    private function bankPayload(BankAccount $bank, float $opening, array $overrides = []): array
    {
        return array_merge([
            'name' => $bank->name,
            'bank_name' => $bank->bank_name,
            'account_number' => $bank->account_number,
            'chart_of_account_id' => $bank->account_id,
            'opening_balance' => $opening,
            'is_active' => true,
        ], $overrides);
    }

    private function coaPayload(ChartOfAccount $account, array $overrides): array
    {
        return array_merge([
            'code' => $account->code,
            'name' => $account->name,
            'type' => $account->type,
            'subtype' => $account->subtype,
            'parent_id' => $account->parent_id,
            'description' => $account->description,
            'is_active' => true,
        ], $overrides);
    }

    private function account(string $code): ChartOfAccount
    {
        return ChartOfAccount::where('code', $code)->firstOrFail();
    }

    private function openingEntries()
    {
        return JournalEntry::where('reference_type', OpeningBalance::class)->orderBy('id')->get();
    }

    /** @return array<string, array{debit: float, credit: float}> keyed by account code */
    private function trialBalance(string $asOf = '2026-12-31'): array
    {
        $tb = app(ReportService::class)->trialBalance(Carbon::parse($asOf));
        $this->assertTrue($tb['balanced']);

        return collect($tb['accounts'])->keyBy('account_code')->all();
    }

    private function manualEntry(string $date): void
    {
        $entry = JournalEntry::create([
            'number' => 'JE-MANUAL-1',
            'date' => $date,
            'description' => 'Manual',
            'status' => 'posted',
            'posted_at' => now(),
        ]);
        $entry->lines()->create(['account_id' => $this->account('1101')->id, 'type' => 'debit', 'amount' => 10]);
        $entry->lines()->create(['account_id' => $this->account('3100')->id, 'type' => 'credit', 'amount' => 10]);
    }
}
