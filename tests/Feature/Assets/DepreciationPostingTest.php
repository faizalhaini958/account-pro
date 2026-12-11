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

/** P2-15 */
class DepreciationPostingTest extends TestCase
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

    public function test_running_depreciation_posts_one_balanced_entry_dr_6290_cr_1210(): void
    {
        $category = $this->category([
            'depreciation_account_id' => $this->accountId('6290'),
            'accumulated_depreciation_account_id' => $this->accountId('1210'),
        ]);
        $asset = $this->asset($category, 12000, 60); // 200.00 a month

        $this->runDepreciation(2026, 11);

        $entries = JournalEntry::with('lines.account')->get();
        $this->assertCount(1, $entries);

        $entry = $entries->first();
        $depreciation = AssetDepreciation::where('asset_id', $asset->id)->sole();

        $this->assertSame('posted', $entry->status);
        $this->assertTrue((bool) $entry->is_system_generated);
        $this->assertSame('2026-11-30', $entry->date->format('Y-m-d'));
        $this->assertSame($depreciation->getMorphClass(), $entry->reference_type);
        $this->assertSame($depreciation->id, (int) $entry->reference_id);
        $this->assertSame([
            ['1210', 'credit', '200.00'],
            ['6290', 'debit', '200.00'],
        ], $this->lines($entry));

        $this->assertSame('posted', $depreciation->status);
        $this->assertSame($entry->id, (int) $depreciation->journal_entry_id);

        $asset->refresh();
        $this->assertSame('200.00', $asset->accumulated_depreciation);
        $this->assertSame('11800.00', $asset->current_book_value);
    }

    public function test_running_depreciation_twice_for_the_same_month_does_not_double_post(): void
    {
        $category = $this->category([
            'depreciation_account_id' => $this->accountId('6290'),
            'accumulated_depreciation_account_id' => $this->accountId('1210'),
        ]);
        $asset = $this->asset($category, 12000, 60);

        $this->runDepreciation(2026, 11);
        $this->runDepreciation(2026, 11);
        $this->post(route('assets.depreciation.post'), ['year' => 2026, 'month' => 11])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, JournalEntry::count());
        $this->assertSame(1, AssetDepreciation::count());
        $this->assertSame('200.00', $asset->fresh()->accumulated_depreciation);
    }

    public function test_category_without_gl_accounts_falls_back_to_default_chart_codes(): void
    {
        $category = $this->category();
        $this->asset($category, 6000, 12); // 500.00 a month

        $this->runDepreciation(2026, 11);

        $entry = JournalEntry::with('lines.account')->sole();
        $this->assertSame([
            ['1210', 'credit', '500.00'],
            ['6290', 'debit', '500.00'],
        ], $this->lines($entry));
    }

    public function test_missing_accounts_leave_the_record_draft_and_report_an_error(): void
    {
        ChartOfAccount::where('code', '6290')->update(['is_active' => false]);
        $asset = $this->asset($this->category(), 6000, 12);

        $this->post(route('assets.depreciation.calculate'), ['year' => 2026, 'month' => 11]);
        $this->post(route('assets.depreciation.post'), ['year' => 2026, 'month' => 11])
            ->assertSessionHas('error', fn ($message) => str_contains($message, $asset->asset_code));

        $this->assertSame(0, JournalEntry::count());
        $this->assertSame('draft', AssetDepreciation::sole()->status);
        $this->assertSame('0.00', $asset->fresh()->accumulated_depreciation);
    }

    public function test_each_asset_is_posted_to_its_own_accounts(): void
    {
        $category = $this->category([
            'depreciation_account_id' => $this->accountId('6290'),
            'accumulated_depreciation_account_id' => $this->accountId('1210'),
        ]);
        $this->asset($category, 12000, 60);

        $otherExpense = ChartOfAccount::create([
            'code' => '6291',
            'name' => 'Depreciation - Vehicles',
            'type' => 'expense',
            'subtype' => 'depreciation',
            'is_active' => true,
        ]);
        $this->asset($category, 2400, 24, ['depreciation_account_id' => $otherExpense->id]); // 100.00 a month

        $this->runDepreciation(2026, 11);

        $lines = JournalEntry::with('lines.account')->get()
            ->flatMap(fn (JournalEntry $entry) => $this->lines($entry))
            ->sort()->values()->all();

        $this->assertSame([
            ['1210', 'credit', '100.00'],
            ['1210', 'credit', '200.00'],
            ['6290', 'debit', '200.00'],
            ['6291', 'debit', '100.00'],
        ], $lines);
        $this->assertSame(0, AssetDepreciation::draft()->count());
    }

    private function runDepreciation(int $year, int $month): void
    {
        $this->post(route('assets.depreciation.calculate'), ['year' => $year, 'month' => $month])
            ->assertSessionHasNoErrors();
        $this->post(route('assets.depreciation.post'), ['year' => $year, 'month' => $month])
            ->assertSessionHasNoErrors()
            ->assertSessionMissing('error');
    }

    private function category(array $attributes = []): AssetCategory
    {
        return AssetCategory::create(array_merge([
            'code' => 'EQ'.(AssetCategory::count() + 1),
            'name' => 'Equipment',
            'depreciation_method' => 'straight_line',
            'useful_life_years' => 5,
        ], $attributes));
    }

    private function asset(AssetCategory $category, float $cost, int $months, array $attributes = []): Asset
    {
        return Asset::create(array_merge([
            'asset_code' => 'AST-'.(Asset::count() + 1),
            'name' => 'Asset '.(Asset::count() + 1),
            'asset_category_id' => $category->id,
            'purchase_date' => '2026-01-01',
            'in_service_date' => '2026-01-01',
            'purchase_cost' => $cost,
            'depreciation_method' => 'straight_line',
            'useful_life_months' => $months,
            'salvage_value' => 0,
            'accumulated_depreciation' => 0,
            'current_book_value' => $cost,
            'status' => 'active',
        ], $attributes));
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
