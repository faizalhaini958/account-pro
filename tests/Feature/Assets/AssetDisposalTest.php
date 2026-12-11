<?php

namespace Tests\Feature\Assets;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetDepreciation;
use App\Models\ChartOfAccount;
use App\Models\JournalEntry;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Loose end 1: disposing of an asset posts it off the books, with the gain or loss. */
class AssetDisposalTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Concerns\AssertsBooksBalance;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $user = User::factory()->create(['is_super_admin' => true, 'current_tenant_id' => $this->tenant->id]);
        $user->tenants()->attach($this->tenant->id, ['is_active' => true]);
        TenantContext::setTenant($this->tenant);
        $this->actingAs($user);
    }

    public function test_sale_above_book_value_posts_the_gain_to_4310(): void
    {
        $asset = $this->asset(12000, 2000); // book value 10,000

        $this->dispose($asset, ['disposal_method' => 'sold', 'disposal_amount' => 11000, 'disposal_account_id' => $this->accountId('1102')])
            ->assertSessionHasNoErrors()->assertSessionMissing('error');

        $asset->refresh();
        $entry = JournalEntry::with('lines.account')->findOrFail($asset->disposal_journal_id);

        $this->assertSame('sold', $asset->status);
        $this->assertSame('0.00', $asset->current_book_value);
        $this->assertSame(1000.0, $asset->disposal_gain_loss);
        $this->assertSame('2026-11-15', $entry->date->format('Y-m-d'));
        $this->assertSame($asset->getMorphClass(), $entry->reference_type);
        $this->assertSame([
            ['1102', 'debit', '11000.00'],
            ['1202', 'credit', '12000.00'],
            ['1210', 'debit', '2000.00'],
            ['4310', 'credit', '1000.00'],
        ], $this->lines($entry));
    }

    public function test_scrapping_without_proceeds_posts_the_book_value_as_a_loss_to_6340(): void
    {
        $asset = $this->asset(12000, 2000);

        $this->dispose($asset, ['disposal_method' => 'scrapped'])->assertSessionHasNoErrors()->assertSessionMissing('error');

        $asset->refresh();
        $this->assertSame('disposed', $asset->status);
        $this->assertSame(-10000.0, $asset->disposal_gain_loss);
        $this->assertSame([
            ['1202', 'credit', '12000.00'],
            ['1210', 'debit', '2000.00'],
            ['6340', 'debit', '10000.00'],
        ], $this->lines(JournalEntry::with('lines.account')->findOrFail($asset->disposal_journal_id)));
    }

    public function test_gain_falls_back_to_other_income_when_4310_is_missing(): void
    {
        ChartOfAccount::where('code', '4310')->delete();
        $asset = $this->asset(1000, 0);

        $this->dispose($asset, ['disposal_amount' => 1500, 'disposal_account_id' => $this->accountId('1101')])
            ->assertSessionMissing('error');

        $codes = collect($this->lines(JournalEntry::with('lines.account')->sole()))->pluck(0)->all();
        $this->assertContains('4300', $codes);
    }

    public function test_proceeds_need_an_account_and_nothing_changes_without_one(): void
    {
        $asset = $this->asset(12000, 2000);

        $this->dispose($asset, ['disposal_amount' => 500])->assertSessionHasErrors('disposal_account_id');

        $this->assertSame('active', $asset->fresh()->status);
        $this->assertSame(0, JournalEntry::count());
    }

    public function test_a_fixed_asset_account_cannot_receive_the_proceeds(): void
    {
        $asset = $this->asset(12000, 2000);

        $this->dispose($asset, ['disposal_amount' => 500, 'disposal_account_id' => $this->accountId('1203')])
            ->assertSessionHasErrors('disposal_account_id');
    }

    public function test_an_asset_cannot_be_disposed_of_twice(): void
    {
        $asset = $this->asset(12000, 2000);

        $this->dispose($asset, ['disposal_method' => 'scrapped'])->assertSessionMissing('error');
        $this->dispose($asset, ['disposal_method' => 'scrapped'])->assertSessionHas('error');

        $this->assertSame(1, JournalEntry::count());
    }

    public function test_a_fully_depreciated_asset_can_be_disposed_of(): void
    {
        $asset = $this->asset(5000, 5000, ['status' => 'fully_depreciated', 'current_book_value' => 0]);

        $this->dispose($asset, ['disposal_method' => 'scrapped'])->assertSessionMissing('error');

        $this->assertSame([
            ['1202', 'credit', '5000.00'],
            ['1210', 'debit', '5000.00'],
        ], $this->lines(JournalEntry::with('lines.account')->sole()));
    }

    public function test_draft_depreciation_up_to_the_disposal_date_must_be_posted_first(): void
    {
        $asset = $this->asset(12000, 0);
        $this->draftDepreciation($asset, 2026, 10);

        $this->dispose($asset, ['disposal_method' => 'scrapped'])->assertSessionHas('error');
        $this->assertSame('active', $asset->fresh()->status);
        $this->assertSame(0, JournalEntry::count());
    }

    public function test_draft_depreciation_after_the_disposal_date_is_dropped(): void
    {
        $asset = $this->asset(12000, 0);
        $this->draftDepreciation($asset, 2026, 12);

        $this->dispose($asset, ['disposal_method' => 'scrapped'])->assertSessionMissing('error');

        $this->assertSame(0, AssetDepreciation::where('asset_id', $asset->id)->count());
    }

    public function test_the_asset_needs_a_cost_account(): void
    {
        $category = AssetCategory::create(['code' => 'NOACC', 'name' => 'No account', 'depreciation_method' => 'straight_line', 'useful_life_years' => 5]);
        $asset = $this->asset(1000, 0, ['asset_category_id' => $category->id]);

        $this->dispose($asset, ['disposal_method' => 'scrapped'])->assertSessionHas('error');

        $this->assertSame('active', $asset->fresh()->status);
        $this->assertSame(0, JournalEntry::count());
    }

    private function dispose(Asset $asset, array $data)
    {
        return $this->post(route('assets.dispose', $asset), array_merge([
            'disposal_date' => '2026-11-15',
            'disposal_method' => 'sold',
        ], $data));
    }

    private function asset(float $cost, float $accumulated, array $attributes = []): Asset
    {
        $category = AssetCategory::firstOrCreate(['code' => 'EQ'], [
            'name' => 'Equipment',
            'depreciation_method' => 'straight_line',
            'useful_life_years' => 5,
            'asset_account_id' => $this->accountId('1202'),
            'depreciation_account_id' => $this->accountId('6290'),
            'accumulated_depreciation_account_id' => $this->accountId('1210'),
        ]);

        return Asset::create(array_merge([
            'asset_code' => 'AST-'.(Asset::count() + 1),
            'name' => 'Laptop',
            'asset_category_id' => $category->id,
            'purchase_date' => '2026-01-01',
            'purchase_cost' => $cost,
            'depreciation_method' => 'straight_line',
            'useful_life_months' => 60,
            'salvage_value' => 0,
            'accumulated_depreciation' => $accumulated,
            'current_book_value' => $cost - $accumulated,
            'last_depreciation_date' => $accumulated > 0 ? '2026-10-31' : null,
            'status' => 'active',
        ], $attributes));
    }

    private function draftDepreciation(Asset $asset, int $year, int $month): void
    {
        AssetDepreciation::create([
            'tenant_id' => $this->tenant->id,
            'asset_id' => $asset->id,
            'depreciation_date' => now()->setDate($year, $month, 1)->endOfMonth()->toDateString(),
            'period_year' => $year,
            'period_month' => $month,
            'opening_book_value' => $asset->current_book_value,
            'depreciation_amount' => 200,
            'accumulated_depreciation' => 200,
            'closing_book_value' => $asset->current_book_value - 200,
            'depreciation_method' => 'straight_line',
            'status' => 'draft',
        ]);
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
