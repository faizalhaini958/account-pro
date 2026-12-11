<?php

namespace Tests\Feature\Assets;

use App\Models\Asset;
use App\Models\AssetDepreciation;
use App\Models\ChartOfAccount;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Creating an asset posts its purchase; edits repost it, deletes reverse it. */
class AssetAcquisitionTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Concerns\AssertsBooksBalance;

    protected function setUp(): void
    {
        parent::setUp();

        $tenant = Tenant::factory()->create();
        $user = User::factory()->create(['is_super_admin' => true, 'current_tenant_id' => $tenant->id]);
        $user->tenants()->attach($tenant->id, ['is_active' => true]);
        TenantContext::setTenant($tenant);
        $this->actingAs($user);
    }

    public function test_a_paid_asset_posts_dr_asset_cost_cr_the_paying_account_on_the_purchase_date(): void
    {
        $this->create(['acquisition_method' => 'paid', 'acquisition_account_id' => $this->accountId('1102')])
            ->assertSessionHasNoErrors()->assertSessionMissing('error');

        $asset = Asset::sole();
        $entry = JournalEntry::with('lines.account')->findOrFail($asset->acquisition_journal_id);

        $this->assertSame('2026-03-01', $entry->date->format('Y-m-d'));
        $this->assertSame([['1102', 'credit', '6000.00'], ['1202', 'debit', '6000.00']], $this->lines($entry));
    }

    public function test_an_asset_owned_before_the_app_credits_opening_balance_equity(): void
    {
        $this->create(['acquisition_method' => 'opening'])->assertSessionHasNoErrors();

        $entry = JournalEntry::with('lines.account')->sole();
        $this->assertSame([['1202', 'debit', '6000.00'], ['3900', 'credit', '6000.00']], $this->lines($entry));
    }

    public function test_an_already_recorded_purchase_posts_nothing(): void
    {
        $this->create(['acquisition_method' => 'recorded'])->assertSessionHasNoErrors();

        $this->assertSame(1, Asset::count());
        $this->assertSame(0, JournalEntry::count());
    }

    public function test_paid_needs_a_paying_account_and_not_accounts_payable(): void
    {
        $this->create(['acquisition_method' => 'paid'])->assertSessionHasErrors('acquisition_account_id');
        $this->create(['acquisition_method' => 'paid', 'acquisition_account_id' => $this->accountId('2101')])
            ->assertSessionHasErrors('acquisition_account_id');

        // Hire purchase (a loan) is fine.
        $this->create(['acquisition_method' => 'paid', 'acquisition_account_id' => $this->accountId('2202')])
            ->assertSessionHasNoErrors();
    }

    public function test_a_posted_purchase_needs_an_asset_account(): void
    {
        $this->create(['acquisition_method' => 'opening', 'asset_account_id' => null])->assertSessionHasErrors('asset_account_id');

        $this->assertSame(0, Asset::count());
    }

    public function test_changing_the_cost_reverses_and_reposts_the_purchase(): void
    {
        $this->create(['acquisition_method' => 'paid', 'acquisition_account_id' => $this->accountId('1102')]);
        $asset = Asset::sole();
        $first = $asset->acquisition_journal_id;

        $this->patch(route('assets.update', $asset), $this->payload(['purchase_cost' => 7000, 'acquisition_method' => 'paid', 'acquisition_account_id' => $this->accountId('1102')]))
            ->assertSessionHasNoErrors()->assertSessionMissing('error');

        $asset->refresh();
        $this->assertNotSame($first, $asset->acquisition_journal_id);
        $this->assertSame('7000.00', $asset->current_book_value);
        $this->assertSame(7000.0, $this->balance('1202'));
        $this->assertSame(-7000.0, $this->balance('1102'));
        // The reversal sits in the original period.
        $this->assertSame('2026-03-01', JournalEntry::where('reference_number', 'like', 'REV-%')->sole()->date->format('Y-m-d'));
    }

    public function test_editing_only_the_name_leaves_the_entry_alone(): void
    {
        $this->create(['acquisition_method' => 'opening']);
        $asset = Asset::sole();

        $this->patch(route('assets.update', $asset), $this->payload(['name' => 'Renamed', 'acquisition_method' => 'opening']))
            ->assertSessionHasNoErrors();

        $this->assertSame(1, JournalEntry::count());
    }

    public function test_cost_is_fixed_once_depreciation_is_posted(): void
    {
        $this->create(['acquisition_method' => 'opening']);
        $asset = Asset::sole();
        $this->runDepreciation();

        $this->patch(route('assets.update', $asset), $this->payload(['purchase_cost' => 9000, 'acquisition_method' => 'opening']))
            ->assertSessionHas('error');
        $this->assertSame('6000.00', $asset->fresh()->purchase_cost);

        $this->delete(route('assets.destroy', $asset))->assertSessionHas('error');
        $this->assertNotSoftDeleted($asset);
    }

    public function test_deleting_an_asset_reverses_its_purchase(): void
    {
        $this->create(['acquisition_method' => 'paid', 'acquisition_account_id' => $this->accountId('1102')]);
        $asset = Asset::sole();

        $this->delete(route('assets.destroy', $asset))->assertSessionMissing('error');

        $this->assertSoftDeleted($asset);
        $this->assertSame(0.0, $this->balance('1202'));
        $this->assertSame(0.0, $this->balance('1102'));
    }

    public function test_buying_then_selling_leaves_nothing_on_the_asset_account(): void
    {
        $this->create(['acquisition_method' => 'paid', 'acquisition_account_id' => $this->accountId('1102')]);
        $asset = Asset::sole();
        $this->runDepreciation(); // 100.00 for March

        $this->post(route('assets.dispose', $asset), [
            'disposal_date' => '2026-04-15',
            'disposal_method' => 'sold',
            'disposal_amount' => 6200,
            'disposal_account_id' => $this->accountId('1102'),
        ])->assertSessionHasNoErrors()->assertSessionMissing('error');

        $this->assertSame(0.0, $this->balance('1202'));
        $this->assertSame(0.0, $this->balance('1210'));
        $this->assertSame(-300.0, $this->balance('4310')); // 6,200 - (6,000 - 100), a credit
    }

    private function create(array $overrides)
    {
        return $this->post(route('assets.store'), $this->payload($overrides));
    }

    private function payload(array $overrides): array
    {
        return array_merge([
            'asset_code' => 'AST-1',
            'name' => 'Delivery van',
            'purchase_date' => '2026-03-01',
            'purchase_cost' => 6000,
            'depreciation_method' => 'straight_line',
            'useful_life_months' => 60,
            'salvage_value' => 0,
            'asset_account_id' => $this->accountId('1202'),
            'depreciation_account_id' => $this->accountId('6290'),
            'accumulated_depreciation_account_id' => $this->accountId('1210'),
        ], $overrides);
    }

    private function runDepreciation(): void
    {
        $this->post(route('assets.depreciation.calculate'), ['year' => 2026, 'month' => 3])->assertSessionHasNoErrors();
        $this->post(route('assets.depreciation.post'), ['year' => 2026, 'month' => 3])->assertSessionMissing('error');
        $this->assertSame(1, AssetDepreciation::where('status', 'posted')->count());
    }

    /** Debits minus credits on posted entries. */
    private function balance(string $code): float
    {
        return round((float) JournalLine::where('account_id', $this->accountId($code))
            ->whereHas('journalEntry', fn ($q) => $q->where('status', 'posted'))
            ->get()
            ->sum(fn ($l) => $l->type === 'debit' ? (float) $l->amount : -(float) $l->amount), 2);
    }

    private function accountId(string $code): int
    {
        return ChartOfAccount::where('code', $code)->value('id');
    }

    /** @return array<int, array{0: string, 1: string, 2: string}> */
    private function lines(JournalEntry $entry): array
    {
        return $entry->lines
            ->map(fn ($line) => [$line->account->code, $line->type, number_format((float) $line->amount, 2, '.', '')])
            ->sort()->values()->all();
    }
}
