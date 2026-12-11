<?php

namespace Tests\Feature\Accounting;

use App\Models\ChartOfAccount;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** P2-13 */
class ChartOfAccountProtectionTest extends TestCase
{
    use \Tests\Concerns\AssertsBooksBalance;
    use RefreshDatabase;

    private Tenant $tenant;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->tenant = Tenant::factory()->create();
        $this->user = User::factory()->create([
            'is_super_admin' => true,
            'current_tenant_id' => $this->tenant->id,
        ]);
        $this->user->tenants()->attach($this->tenant->id, ['is_active' => true]);
        TenantContext::setTenant($this->tenant->fresh());
        $this->actingAs($this->user);
    }

    public function test_account_with_journal_lines_cannot_be_deleted(): void
    {
        $account = $this->account('6230');
        $this->postLines($account, $this->account('1101'));

        $this->from(route('accounting.coa.index'))
            ->delete(route('accounting.coa.destroy', $account))
            ->assertRedirect(route('accounting.coa.index'))
            ->assertSessionHas('error', fn ($message) => str_contains($message, 'transaksi'));

        $this->assertNotSoftDeleted($account);
        $this->assertSame(2, JournalLine::count());
    }

    public function test_system_account_cannot_be_deleted(): void
    {
        $account = $this->account('1000');
        $this->assertTrue($account->is_system);

        $this->from(route('accounting.coa.index'))
            ->delete(route('accounting.coa.destroy', $account))
            ->assertSessionHas('error', fn ($message) => str_contains($message, 'akaun sistem'));

        $this->assertNotSoftDeleted($account);
    }

    public function test_account_used_in_gl_settings_cannot_be_deleted(): void
    {
        $account = $this->account('1120'); // inventory role, not a system account
        $this->assertFalse($account->is_system);

        $this->from(route('accounting.coa.index'))
            ->delete(route('accounting.coa.destroy', $account))
            ->assertSessionHas('error', fn ($message) => str_contains($message, 'Akaun GL'));

        $this->assertNotSoftDeleted($account);
    }

    public function test_unused_non_system_account_can_be_deleted(): void
    {
        $account = $this->account('6900');

        $this->delete(route('accounting.coa.destroy', $account))
            ->assertRedirect(route('accounting.coa.index'))
            ->assertSessionHas('success');

        $this->assertSoftDeleted($account);
    }

    public function test_type_and_code_of_used_account_cannot_change(): void
    {
        $account = $this->account('6230');
        $this->postLines($account, $this->account('1101'));

        $this->put(route('accounting.coa.update', $account), $this->form($account, ['type' => 'asset']))
            ->assertSessionHasErrors('type');

        $this->put(route('accounting.coa.update', $account), $this->form($account, ['code' => '6231']))
            ->assertSessionHasErrors('code');

        $account->refresh();
        $this->assertSame('6230', $account->code);
        $this->assertSame('expense', $account->type);

        // Other fields stay editable.
        $this->put(route('accounting.coa.update', $account), $this->form($account, ['name' => 'Bekalan Pejabat']))
            ->assertSessionHasNoErrors();
        $this->assertSame('Bekalan Pejabat', $account->fresh()->name);
    }

    public function test_account_used_in_gl_settings_keeps_its_code_and_stays_active(): void
    {
        $account = $this->account('1120');

        $this->put(route('accounting.coa.update', $account), $this->form($account, ['code' => '1121']))
            ->assertSessionHasErrors('code');

        $this->put(route('accounting.coa.update', $account), $this->form($account, ['is_active' => false]))
            ->assertSessionHasErrors('is_active');

        $this->assertSame('1120', $account->fresh()->code);
        $this->assertTrue($account->fresh()->is_active);
    }

    public function test_type_and_subtype_must_be_enum_values(): void
    {
        $account = $this->account('6900');

        $this->put(route('accounting.coa.update', $account), $this->form($account, ['type' => 'revenue']))
            ->assertSessionHasErrors('type');

        $this->put(route('accounting.coa.update', $account), $this->form($account, ['subtype' => 'not_a_subtype']))
            ->assertSessionHasErrors('subtype');

        $this->put(route('accounting.coa.update', $account), $this->form($account, ['type' => 'cogs', 'subtype' => 'freight', 'code' => '5201']))
            ->assertSessionHasNoErrors();
        $this->assertSame(['5201', 'cogs', 'freight'], [$account->fresh()->code, $account->fresh()->type, $account->fresh()->subtype]);
    }

    public function test_deactivated_account_is_hidden_from_pickers_but_stays_in_trial_balance(): void
    {
        $account = $this->account('6230');
        $this->postLines($account, $this->account('1101'));

        $this->post(route('accounting.coa.deactivate', $account))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');
        $this->assertFalse($account->fresh()->is_active);

        // The pickers live in the Index pages' dialogs (P4-03 removed the dead create routes).
        $this->get(route('accounting.journals.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('accounts', fn ($accounts) => ! collect($accounts)->contains('id', $account->id))->etc());

        $this->get(route('purchase.expense-categories.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('accounts', fn ($accounts) => ! collect($accounts)->contains('id', $account->id)
                    && collect($accounts)->contains('code', '6900'))
                ->etc());

        $this->get(route('reports.trial-balance'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('report.accounts', fn ($rows) => collect($rows)->contains(
                    fn ($row) => $row['account_code'] === '6230' && (float) $row['debit'] === 50.0
                ))
                ->where('report.balanced', true)
                ->etc());

        $this->post(route('accounting.coa.activate', $account))->assertSessionHas('success');
        $this->assertTrue($account->fresh()->is_active);
    }

    public function test_account_used_in_gl_settings_cannot_be_deactivated(): void
    {
        $account = $this->account('1120');

        $this->from(route('accounting.coa.index'))
            ->post(route('accounting.coa.deactivate', $account))
            ->assertSessionHas('error', fn ($message) => str_contains($message, 'Akaun GL'));

        $this->assertTrue($account->fresh()->is_active);
    }

    public function test_database_refuses_to_hard_delete_an_account_with_journal_lines(): void
    {
        $account = $this->account('6230');
        $this->postLines($account, $this->account('1101'));

        $this->expectException(QueryException::class);

        DB::table('chart_of_accounts')->where('id', $account->id)->delete();
    }

    private function account(string $code): ChartOfAccount
    {
        return ChartOfAccount::where('tenant_id', $this->tenant->id)->where('code', $code)->firstOrFail();
    }

    /** Posted entry: Dr $debit 50.00 / Cr $credit 50.00. */
    private function postLines(ChartOfAccount $debit, ChartOfAccount $credit): JournalEntry
    {
        $entry = JournalEntry::factory()->create([
            'tenant_id' => $this->tenant->id,
            'date' => now()->subDay(),
            'reference_type' => null,
            'reference_id' => null,
        ]);

        JournalLine::create(['journal_entry_id' => $entry->id, 'account_id' => $debit->id, 'type' => 'debit', 'amount' => 50]);
        JournalLine::create(['journal_entry_id' => $entry->id, 'account_id' => $credit->id, 'type' => 'credit', 'amount' => 50]);

        return $entry;
    }

    private function form(ChartOfAccount $account, array $overrides): array
    {
        return array_merge([
            'code' => $account->code,
            'name' => $account->name,
            'type' => $account->type,
            'subtype' => $account->subtype,
            'parent_id' => $account->parent_id,
            'description' => $account->description,
            'is_active' => $account->is_active,
        ], $overrides);
    }
}
