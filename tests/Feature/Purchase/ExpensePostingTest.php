<?php

namespace Tests\Feature\Purchase;

use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\ChartOfAccount;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Tenant;
use App\Models\User;
use App\Services\ReportService;
use App\Services\TenantContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** P2-11 + decision D7: expenses post to the GL on save; edits reverse and repost; delete = void. */
class ExpensePostingTest extends TestCase
{
    use \Tests\Concerns\AssertsBooksBalance;
    use RefreshDatabase;

    private Tenant $tenant;

    private User $user;

    private ExpenseCategory $rent;

    private BankAccount $bank;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->tenant = Tenant::factory()->create();
        TenantContext::setTenant($this->tenant);
        $this->user = User::factory()->create(['is_super_admin' => true, 'current_tenant_id' => $this->tenant->id]);
        $this->user->tenants()->attach($this->tenant->id, ['is_active' => true]);
        $this->actingAs($this->user);

        $this->rent = ExpenseCategory::create(['name' => 'Rent', 'account_id' => $this->accountId('6200'), 'is_active' => true]);
        $this->bank = BankAccount::factory()->create([
            'tenant_id' => $this->tenant->id,
            'account_id' => $this->accountId('1102'),
        ]);
    }

    protected function tearDown(): void
    {
        $this->checkBooksBalance();
        TenantContext::clear();
        File::delete(File::glob(storage_path('app/repairs/backfill-expense-postings-*.json')));

        parent::tearDown();
    }

    public function test_store_posts_one_balanced_entry_debiting_the_category_and_crediting_the_bank(): void
    {
        $this->storeExpense(['amount' => 150.50])->assertSessionHasNoErrors()->assertSessionMissing('error');

        $expense = Expense::latest('id')->firstOrFail();
        $this->assertSame('posted', $expense->status);
        $this->assertNotNull($expense->journal_entry_id);

        $entries = JournalEntry::where('reference_type', $expense->getMorphClass())->where('reference_id', $expense->id)->get();
        $this->assertCount(1, $entries);
        $entry = $entries->first();
        $this->assertSame($expense->journal_entry_id, $entry->id);
        $this->assertSame('posted', $entry->status);
        $this->assertSame('2026-12-08', $entry->date->toDateString());
        $this->assertSame($expense->number, $entry->reference_number);

        $this->assertCount(2, $entry->lines);
        $this->assertLine($entry, '6200', 'debit', 150.50);
        $this->assertLine($entry, '1102', 'credit', 150.50);
    }

    public function test_cash_expense_without_a_bank_account_credits_cash_in_hand(): void
    {
        $this->storeExpense(['payment_method' => 'Cash', 'bank_account_id' => null, 'amount' => 40])
            ->assertSessionHasNoErrors()->assertSessionMissing('error');

        $entry = Expense::latest('id')->firstOrFail()->journalEntry;
        $this->assertLine($entry, '6200', 'debit', 40);
        $this->assertLine($entry, '1101', 'credit', 40);
    }

    public function test_category_without_a_gl_account_is_rejected_and_nothing_is_saved(): void
    {
        $unmapped = ExpenseCategory::create(['name' => 'Misc', 'account_id' => null, 'is_active' => true]);

        $this->storeExpense(['expense_category_id' => $unmapped->id])->assertSessionHas('error');

        $this->assertSame(0, Expense::count());
        $this->assertSame(0, JournalEntry::count());
    }

    public function test_non_cash_expense_without_a_bank_account_is_rejected(): void
    {
        $this->storeExpense(['payment_method' => 'Bank Transfer', 'bank_account_id' => null])->assertSessionHasErrors('bank_account_id');

        $this->assertSame(0, Expense::count());
        $this->assertSame(0, JournalEntry::count());
    }

    public function test_editing_reverses_the_old_entry_and_posts_the_new_amount(): void
    {
        $this->storeExpense(['amount' => 150]);
        $expense = Expense::latest('id')->firstOrFail();
        $oldEntryId = $expense->journal_entry_id;

        $utilities = ExpenseCategory::create(['name' => 'Utilities', 'account_id' => $this->accountId('6210'), 'is_active' => true]);

        $this->put(route('purchase.expenses.update', $expense), $this->payload([
            'amount' => 200,
            'expense_category_id' => $utilities->id,
        ]))->assertSessionHasNoErrors()->assertSessionMissing('error');

        $expense->refresh();
        $this->assertSame('posted', $expense->status);
        $this->assertNotSame($oldEntryId, $expense->journal_entry_id);
        $this->assertEquals(200, $expense->amount);

        $entries = JournalEntry::where('reference_type', $expense->getMorphClass())->where('reference_id', $expense->id)->get();
        $this->assertCount(3, $entries, 'original + reversal + new posting');
        $old = JournalEntry::findOrFail($oldEntryId);
        $reversal = $entries->firstWhere('reference_number', 'REV-'.$old->number);
        $this->assertNotNull($reversal);
        $this->assertSame('2026-12-08', $reversal->date->toDateString(), 'reversal stays in the original period');

        $this->assertLine($expense->journalEntry, '6210', 'debit', 200);
        $this->assertLine($expense->journalEntry, '1102', 'credit', 200);

        // Net effect = the new expense only.
        $this->assertEquals(0, $this->net('6200'));
        $this->assertEquals(200, $this->net('6210'));
        $this->assertEquals(-200, $this->net('1102'));

        $report = app(ReportService::class)->profitAndLoss(Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'));
        $this->assertEquals(200, $report['expenses']['total']);
    }

    public function test_editing_only_the_description_keeps_the_entry(): void
    {
        $this->storeExpense(['amount' => 150]);
        $expense = Expense::latest('id')->firstOrFail();

        $this->put(route('purchase.expenses.update', $expense), $this->payload([
            'amount' => '150.00',
            'description' => 'Sewa pejabat Disember',
            'reference_number' => 'INV-77',
        ]))->assertSessionHasNoErrors()->assertSessionMissing('error');

        $fresh = $expense->fresh();
        $this->assertSame('Sewa pejabat Disember', $fresh->description);
        $this->assertSame($expense->journal_entry_id, $fresh->journal_entry_id);
        $this->assertSame(1, JournalEntry::count());
    }

    public function test_another_tenants_bank_account_is_never_credited(): void
    {
        $other = Tenant::factory()->create();
        $foreign = BankAccount::factory()->create([
            'tenant_id' => $other->id,
            'account_id' => ChartOfAccount::withoutGlobalScopes()->where('tenant_id', $other->id)->where('code', '1102')->value('id'),
        ]);

        $this->storeExpense(['bank_account_id' => $foreign->id])->assertSessionHasErrors('bank_account_id'); // rejected by tenant_exists before posting

        $this->assertSame(0, Expense::count());
        $this->assertSame(0, JournalEntry::count());
    }

    public function test_a_failed_repost_keeps_the_old_entry_and_values(): void
    {
        $this->storeExpense(['amount' => 150]);
        $expense = Expense::latest('id')->firstOrFail();
        $unmapped = ExpenseCategory::create(['name' => 'Misc', 'account_id' => null, 'is_active' => true]);

        $this->put(route('purchase.expenses.update', $expense), $this->payload([
            'amount' => 999,
            'expense_category_id' => $unmapped->id,
        ]))->assertSessionHas('error');

        $fresh = $expense->fresh();
        $this->assertEquals(150, $fresh->amount);
        $this->assertSame($expense->journal_entry_id, $fresh->journal_entry_id);
        $this->assertSame(1, JournalEntry::count(), 'no reversal written');
    }

    public function test_void_reverses_the_entry_and_keeps_the_record(): void
    {
        $this->storeExpense(['amount' => 150]);
        $expense = Expense::latest('id')->firstOrFail();

        $this->delete(route('purchase.expenses.destroy', $expense))->assertSessionMissing('error')->assertRedirect();

        $expense->refresh();
        $this->assertNotSoftDeleted($expense);
        $this->assertSame('void', $expense->status);

        $original = $expense->journalEntry;
        $this->assertSame('posted', $original->status, 'original stays posted; the reversal cancels it');
        $this->assertSame(1, JournalEntry::where('reference_number', 'REV-'.$original->number)->count());
        $this->assertEquals(0, $this->net('6200'));
        $this->assertEquals(0, $this->net('1102'));

        // Second void: refused, no second reversal.
        $this->delete(route('purchase.expenses.destroy', $expense))->assertSessionHas('error');
        $this->assertSame(1, JournalEntry::where('reference_number', 'REV-'.$original->number)->count());

        // A void expense cannot be edited.
        $this->put(route('purchase.expenses.update', $expense), $this->payload(['amount' => 10]))->assertSessionHas('error');
        $this->assertEquals(150, $expense->fresh()->amount);
        $this->assertSame(2, JournalEntry::count());
        $this->get(route('purchase.expenses.edit', $expense))->assertRedirect(route('purchase.expenses.index'));

        $report = app(ReportService::class)->profitAndLoss(Carbon::parse('2026-01-01'), Carbon::parse('2027-12-31'));
        $this->assertEquals(0, $report['expenses']['total']);
    }

    public function test_profit_and_loss_counts_the_expense_exactly_once(): void
    {
        $this->storeExpense(['amount' => 150]);

        $service = app(ReportService::class);
        $pl = $service->profitAndLoss(Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'));
        $this->assertEquals(150, $pl['expenses']['total']);
        $this->assertEquals(-150, $pl['net_profit']);

        $bs = $service->balanceSheet(Carbon::parse('2026-12-31'));
        $this->assertEquals(-150, $bs['retained_earnings']);
        $this->assertTrue($bs['balanced']);
    }

    public function test_backfill_dry_run_changes_nothing_and_apply_posts_missing_entries_once(): void
    {
        $unmapped = ExpenseCategory::create(['name' => 'Misc', 'account_id' => null, 'is_active' => true]);
        $bankExpense = $this->legacyExpense(['amount' => 120, 'bank_account_id' => $this->bank->id, 'payment_method' => 'bank_transfer', 'date' => '2026-03-15']);
        $cashExpense = $this->legacyExpense(['amount' => 30, 'payment_method' => 'cash', 'date' => '2026-04-01']);
        $blocked = $this->legacyExpense(['amount' => 99, 'expense_category_id' => $unmapped->id]);
        $draft = $this->legacyExpense(['amount' => 5, 'status' => 'draft']);
        $void = $this->legacyExpense(['amount' => 6, 'status' => 'void']);

        // The ledger ignores expenses without a journal entry.
        $this->assertEquals(0, app(ReportService::class)->profitAndLoss(Carbon::parse('2026-01-01'), Carbon::parse('2026-12-31'))['expenses']['total']);

        $this->artisan('accounting:backfill-expense-postings')
            ->expectsOutputToContain($blocked->number)
            ->assertSuccessful();
        $this->assertSame(0, JournalEntry::count());
        $this->assertSame(0, AuditLog::where('action', 'expense_posting_backfill')->count());
        $this->assertNull($bankExpense->fresh()->journal_entry_id);

        $this->artisan('accounting:backfill-expense-postings', ['--apply' => true])->assertSuccessful();
        TenantContext::setTenant($this->tenant);

        $bankEntry = $bankExpense->fresh()->journalEntry;
        $this->assertNotNull($bankEntry);
        $this->assertSame('2026-03-15', $bankEntry->date->toDateString());
        $this->assertLine($bankEntry, '6200', 'debit', 120);
        $this->assertLine($bankEntry, '1102', 'credit', 120);

        $cashEntry = $cashExpense->fresh()->journalEntry;
        $this->assertSame('2026-04-01', $cashEntry->date->toDateString());
        $this->assertLine($cashEntry, '1101', 'credit', 30);

        $this->assertNull($blocked->fresh()->journal_entry_id);
        $this->assertNull($draft->fresh()->journal_entry_id);
        $this->assertNull($void->fresh()->journal_entry_id);
        $this->assertSame(2, JournalEntry::count());
        $this->assertSame(1, AuditLog::where('action', 'expense_posting_backfill')->where('tenant_id', $this->tenant->id)->count());
        $this->assertNotEmpty(File::glob(storage_path('app/repairs/backfill-expense-postings-*.json')));

        $this->assertEquals(150, app(ReportService::class)->profitAndLoss(Carbon::parse('2026-01-01'), Carbon::parse('2026-12-31'))['expenses']['total']);

        // Idempotent.
        $this->artisan('accounting:backfill-expense-postings', ['--apply' => true])->assertSuccessful();
        TenantContext::setTenant($this->tenant);
        $this->assertSame(2, JournalEntry::count());
    }

    public function test_backfill_can_be_limited_to_one_tenant(): void
    {
        $this->legacyExpense(['amount' => 10, 'payment_method' => 'cash']);
        $other = Tenant::factory()->create();

        $this->artisan('accounting:backfill-expense-postings', ['--apply' => true, '--tenant' => $other->id])->assertSuccessful();
        TenantContext::setTenant($this->tenant);
        $this->assertSame(0, JournalEntry::count());
    }

    private function storeExpense(array $overrides = [])
    {
        return $this->post(route('purchase.expenses.store'), $this->payload($overrides));
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'date' => '2026-12-08',
            'expense_category_id' => $this->rent->id,
            'amount' => 100,
            'tax_amount' => 0,
            'description' => 'Sewa pejabat',
            'supplier_id' => '0',
            'bank_account_id' => $this->bank->id,
            'payment_method' => 'Bank Transfer',
        ], $overrides);
    }

    private function legacyExpense(array $attributes): Expense
    {
        $id = DB::table('expenses')->insertGetId(array_merge([
            'tenant_id' => $this->tenant->id,
            'number' => 'EXP-'.uniqid(),
            'date' => '2026-02-01',
            'expense_category_id' => $this->rent->id,
            'description' => 'Legacy',
            'amount' => 1,
            'status' => 'posted',
            'payment_method' => 'cash',
            'journal_entry_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ], $attributes));

        return Expense::findOrFail($id);
    }

    private function accountId(string $code): int
    {
        return ChartOfAccount::where('code', $code)->value('id');
    }

    private function assertLine(JournalEntry $entry, string $code, string $type, float $amount): void
    {
        $line = $entry->lines()->where('account_id', $this->accountId($code))->first();
        $this->assertNotNull($line, "no line on {$code}");
        $this->assertSame($type, $line->type);
        $this->assertEquals($amount, (float) $line->amount);
    }

    /** Debit minus credit on an account across all posted entries. */
    private function net(string $code): float
    {
        $lines = JournalLine::query()
            ->join('journal_entries as je', 'je.id', '=', 'journal_lines.journal_entry_id')
            ->where('je.status', 'posted')
            ->where('journal_lines.account_id', $this->accountId($code))
            ->get(['journal_lines.type', 'journal_lines.amount']);

        return round($lines->sum(fn ($l) => $l->type === 'debit' ? (float) $l->amount : -(float) $l->amount), 2);
    }
}
