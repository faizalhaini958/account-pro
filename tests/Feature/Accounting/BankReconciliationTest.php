<?php

namespace Tests\Feature\Accounting;

use App\Models\BankAccount;
use App\Models\BankReconciliation;
use App\Models\CashTransaction;
use App\Models\ChartOfAccount;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Loose ends 2-4: saved bank reconciliation, bank-account delete guard, cash-sale SST rate. */
class BankReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private BankAccount $bank;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $user = User::factory()->create(['is_super_admin' => true, 'current_tenant_id' => $this->tenant->id]);
        $user->tenants()->attach($this->tenant->id, ['is_active' => true]);
        TenantContext::setTenant($this->tenant);
        $this->actingAs($user);

        $this->bank = BankAccount::factory()->create([
            'tenant_id' => $this->tenant->id,
            'account_id' => ChartOfAccount::where('code', '1102')->value('id'),
            'opening_balance' => 0,
        ]);
    }

    public function test_ticks_are_saved_and_shown_as_reconciled(): void
    {
        $in = $this->line(1000, '2026-11-02');
        $out = $this->line(-300, '2026-11-05');

        $this->save('2026-11-30', 1000, [$in->id])->assertSessionHasNoErrors();

        $draft = BankReconciliation::sole();
        $this->assertSame('draft', $draft->status);
        $this->assertSame($draft->id, (int) $in->fresh()->bank_reconciliation_id);
        $this->assertNull($out->fresh()->bank_reconciliation_id);
        $this->assertSame('1000.00', $draft->cleared_balance);

        $this->get(route('accounting.bank-accounts.reconciliation', $this->bank))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('worksheet.draft.id', $draft->id)
                ->where('worksheet.statement_date', '2026-11-30')
                ->where('worksheet.transactions.0.id', $in->id)
                ->where('worksheet.transactions.0.reconciled', true)
                ->where('worksheet.transactions.1.reconciled', false)
                ->etc());
    }

    public function test_finishing_needs_a_zero_difference(): void
    {
        $in = $this->line(1000, '2026-11-02');
        $this->line(-300, '2026-11-05');

        $this->save('2026-11-30', 700, [$in->id], complete: true)->assertSessionHasErrors('statement_balance');

        // Refused as a whole: nothing finished, nothing ticked.
        $this->assertSame(0, BankReconciliation::count());
        $this->assertNull($in->fresh()->bank_reconciliation_id);
    }

    public function test_finished_lines_count_as_previously_cleared_next_time(): void
    {
        $in = $this->line(1000, '2026-11-02');
        $out = $this->line(-300, '2026-11-05');
        $late = $this->line(50, '2026-12-03');

        $this->save('2026-11-30', 700, [$in->id, $out->id], complete: true)->assertSessionHasNoErrors();
        $done = BankReconciliation::sole();
        $this->assertSame('completed', $done->status);
        $this->assertNotNull($done->completed_at);

        $this->get(route('accounting.bank-accounts.reconciliation', [$this->bank, 'statement_date' => '2026-12-31']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('worksheet.draft', null)
                ->where('worksheet.previously_cleared', 700)
                ->where('worksheet.last_reconciled_date', '2026-11-30')
                ->has('worksheet.transactions', 1)
                ->where('worksheet.transactions.0.id', $late->id)
                ->has('worksheet.history', 1)
                ->etc());

        // A cleared line cannot be ticked again, and the next statement can't go back in time.
        $this->save('2026-12-31', 750, [$in->id])->assertSessionHasErrors('line_ids');
        $this->save('2026-11-01', 700, [])->assertSessionHasErrors('statement_date');

        $this->save('2026-12-31', 750, [$late->id], complete: true)->assertSessionHasNoErrors();
        $this->assertSame(2, BankReconciliation::where('status', 'completed')->count());
    }

    public function test_lines_of_another_account_or_after_the_statement_date_are_rejected(): void
    {
        $late = $this->line(100, '2026-12-05');
        $entry = JournalEntry::factory()->create(['tenant_id' => $this->tenant->id, 'date' => '2026-11-01', 'status' => 'posted']);
        $other = JournalLine::create([
            'journal_entry_id' => $entry->id,
            'account_id' => ChartOfAccount::where('code', '1101')->value('id'),
            'type' => 'debit',
            'amount' => 10,
        ]);

        $this->save('2026-11-30', 0, [$late->id])->assertSessionHasErrors('line_ids');
        $this->save('2026-11-30', 0, [$other->id])->assertSessionHasErrors('line_ids');
        $this->assertNull($other->fresh()->bank_reconciliation_id);
    }

    public function test_reopen_keeps_the_ticks_and_discard_clears_them(): void
    {
        $in = $this->line(1000, '2026-11-02');
        $this->save('2026-11-30', 1000, [$in->id], complete: true)->assertSessionHasNoErrors();

        $this->post(route('accounting.bank-accounts.reconciliation.reopen', $this->bank))->assertSessionHasNoErrors();
        $reopened = BankReconciliation::sole();
        $this->assertSame('draft', $reopened->status);
        $this->assertSame($reopened->id, (int) $in->fresh()->bank_reconciliation_id);

        // Only one reconciliation can be open.
        $this->post(route('accounting.bank-accounts.reconciliation.reopen', $this->bank))->assertSessionHasErrors('reconciliation');

        $this->delete(route('accounting.bank-accounts.reconciliation.discard', $this->bank))->assertSessionHasNoErrors();
        $this->assertSame(0, BankReconciliation::count());
        $this->assertNull($in->fresh()->bank_reconciliation_id);
    }

    public function test_a_bank_account_in_use_cannot_be_deleted(): void
    {
        CashTransaction::create([
            'number' => 'CS-0001',
            'type' => 'cash_sale',
            'date' => '2026-11-01',
            'description' => 'Walk-in sale',
            'amount' => 100,
            'tax_amount' => 0,
            'total' => 100,
            'payment_method' => 'bank_transfer',
            'bank_account_id' => $this->bank->id,
            'status' => 'draft',
        ]);

        $this->delete(route('accounting.bank-accounts.destroy', $this->bank))->assertSessionHas('error');

        $this->assertNotSoftDeleted($this->bank);
    }

    public function test_an_unused_bank_account_can_be_deleted(): void
    {
        $this->delete(route('accounting.bank-accounts.destroy', $this->bank))->assertSessionMissing('error');

        $this->assertSoftDeleted($this->bank);
    }

    public function test_cash_sales_use_the_company_sst_rate(): void
    {
        $this->tenant->forceFill(['sst_rate' => 10])->save();

        $this->get(route('sales.cash-transactions.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('sstRate', 10)->etc());
    }

    private function save(string $date, float $balance, array $lineIds, bool $complete = false)
    {
        return $this->post(route('accounting.bank-accounts.reconciliation.save', $this->bank), [
            'statement_date' => $date,
            'statement_balance' => $balance,
            'line_ids' => $lineIds,
            'complete' => $complete,
        ]);
    }

    /** A posted bank line: positive = money in (debit), negative = money out (credit). */
    private function line(float $amount, string $date): JournalLine
    {
        $entry = JournalEntry::factory()->create(['tenant_id' => $this->tenant->id, 'date' => $date, 'status' => 'posted']);

        return JournalLine::create([
            'journal_entry_id' => $entry->id,
            'account_id' => $this->bank->account_id,
            'type' => $amount >= 0 ? 'debit' : 'credit',
            'amount' => abs($amount),
        ]);
    }
}
