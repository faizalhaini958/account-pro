<?php

namespace Tests\Feature\Reports;

use App\Exports\TrialBalanceExport;
use App\Models\ChartOfAccount;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\TestCase;

/** P2-15 */
class TrialBalanceExportTest extends TestCase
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

        // Counted: posted on or before the as-of date.
        $this->entry('2026-11-10', 'posted', [['1101', 'debit', 1060], ['4100', 'credit', 1000], ['2110', 'credit', 60]]);
        $this->entry('2026-11-20', 'posted', [['5100', 'debit', 400], ['1101', 'credit', 400]]);
        // Ignored: draft, void, and after the as-of date.
        $this->entry('2026-11-15', 'draft', [['1101', 'debit', 999], ['4100', 'credit', 999]]);
        $this->entry('2026-11-16', 'void', [['1101', 'debit', 777], ['4100', 'credit', 777]]);
        $this->entry('2026-12-05', 'posted', [['1101', 'debit', 50], ['4100', 'credit', 50]]);
    }

    public function test_excel_export_downloads_with_account_rows_and_totals(): void
    {
        $response = $this->get(route('reports.trial-balance', ['format' => 'excel', 'as_of_date' => '2026-11-30']));

        $response->assertOk();
        $this->assertInstanceOf(BinaryFileResponse::class, $response->baseResponse);
        $this->assertStringContainsString('.xlsx', $response->headers->get('content-disposition'));

        $sheet = IOFactory::load($response->baseResponse->getFile()->getPathname())->getActiveSheet();
        $rows = $sheet->toArray(null, true, false, false);

        $this->assertSame(['Account Code', 'Account Name', 'Type', 'Debit', 'Credit'], $rows[0]);
        $this->assertSame([
            ['1101', 'Cash in Hand', 'Asset', 660.0, 0.0],
            ['2110', 'Sales Tax Payable (SST)', 'Liability', 0.0, 60.0],
            ['4100', 'Sales Revenue', 'Income', 0.0, 1000.0],
            ['5100', 'Cost of Goods Sold', 'Cogs', 400.0, 0.0],
            ['', 'TOTAL', '', 1060.0, 1060.0],
        ], array_map(fn (array $row) => [
            (string) $row[0], (string) $row[1], (string) $row[2], (float) $row[3], (float) $row[4],
        ], array_slice($rows, 1)));
    }

    public function test_export_matches_the_on_screen_trial_balance(): void
    {
        $collection = (new TrialBalanceExport([], $this->tenant->name, '2026-12-31'))->collection();

        $this->assertSame(['', 'TOTAL', '', 1110.0, 1110.0], $collection->last());
        $this->assertSame(['1101', 'Cash in Hand', 'Asset', 710.0, 0.0], $collection->first());
    }

    /** @param array<int, array{0: string, 1: string, 2: int|float}> $lines */
    private function entry(string $date, string $status, array $lines): void
    {
        $entry = JournalEntry::factory()->create([
            'tenant_id' => $this->tenant->id,
            'date' => $date,
            'status' => $status,
        ]);

        foreach ($lines as [$code, $type, $amount]) {
            JournalLine::create([
                'journal_entry_id' => $entry->id,
                'account_id' => ChartOfAccount::where('code', $code)->value('id'),
                'type' => $type,
                'amount' => $amount,
            ]);
        }
    }
}
