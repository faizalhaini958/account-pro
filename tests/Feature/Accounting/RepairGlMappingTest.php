<?php

namespace Tests\Feature\Accounting;

use App\Models\AuditLog;
use App\Models\ChartOfAccount;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Receipt;
use App\Models\Tenant;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** P1-02 */
class RepairGlMappingTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Concerns\AssertsBooksBalance;

    private Tenant $tenant;

    private int $startedAt;

    protected function setUp(): void
    {
        parent::setUp();

        $this->startedAt = time();
        $this->tenant = Tenant::factory()->create();
        TenantContext::setTenant($this->tenant);

        // What the old fallbacks produced on the observer chart.
        $this->entry('JE-00001', Invoice::class, 1, true, [['1200', 'debit', 106], ['4100', 'credit', 100], ['2102', 'credit', 6]]);
        $this->entry('JE-00002', Invoice::class, 1, true, [['1200', 'credit', 106], ['4100', 'debit', 100], ['2102', 'debit', 6]], 'REV-JE-00001');
        $this->entry('JE-00003', Receipt::class, 1, true, [['1102', 'debit', 50], ['1200', 'credit', 50]]);
        // Receipt into a bank account linked to 2102: the 2102 line is the bank side and must stay.
        $this->entry('JE-00004', Receipt::class, 2, true, [['2102', 'debit', 20], ['1200', 'credit', 20]]);
        // Manual journal on 1200 (a real fixed-asset purchase): must stay.
        $this->entry('JE-00005', null, null, false, [['1200', 'debit', 1000], ['3100', 'credit', 1000]]);
    }

    protected function tearDown(): void
    {
        $this->checkBooksBalance();

        foreach (glob(storage_path('app/repairs/repair-gl-mapping-*.json')) ?: [] as $file) {
            if (filemtime($file) >= $this->startedAt) {
                @unlink($file);
            }
        }

        parent::tearDown();
    }

    public function test_dry_run_changes_nothing(): void
    {
        $before = $this->snapshot();

        $this->artisan('accounting:repair-gl-mapping')->assertSuccessful();

        $this->assertSame($before, $this->snapshot());
        $this->assertSame(0, AuditLog::where('action', 'gl_mapping_repair')->count());
    }

    public function test_apply_moves_only_system_invoice_and_receipt_lines(): void
    {
        $this->artisan('accounting:repair-gl-mapping', ['--apply' => true])->assertSuccessful();

        $this->assertSame(['1110', '4100', '2110'], $this->codes('JE-00001'));
        $this->assertSame(['1110', '4100', '2110'], $this->codes('JE-00002'));
        $this->assertSame(['1102', '1110'], $this->codes('JE-00003'));
        $this->assertSame(['2102', '1110'], $this->codes('JE-00004'));
        $this->assertSame(['1200', '3100'], $this->codes('JE-00005'));

        // Trial balance still balances; fixed assets only hold the manual entry.
        $this->assertEquals(
            JournalLine::where('type', 'debit')->sum('amount'),
            JournalLine::where('type', 'credit')->sum('amount'),
        );
        $this->assertEquals(1000, $this->balance('1200'));
        $this->assertEquals(-70, $this->balance('1110'), 'AR: +106 −106 (void pair) −50 −20 (receipts)');
    }

    public function test_apply_writes_an_audit_log_and_an_undo_file_that_restores_the_lines(): void
    {
        $before = $this->snapshot();

        $this->artisan('accounting:repair-gl-mapping', ['--apply' => true])->assertSuccessful();

        $this->assertSame(1, AuditLog::where('action', 'gl_mapping_repair')->where('tenant_id', $this->tenant->id)->count());

        $files = glob(storage_path('app/repairs/repair-gl-mapping-*.json'));
        $this->assertNotEmpty($files);
        $undo = end($files);
        $this->assertCount(6, json_decode(file_get_contents($undo), true));

        $this->artisan('accounting:repair-gl-mapping', ['--undo' => $undo, '--apply' => true])->assertSuccessful();

        $this->assertSame($before, $this->snapshot());
    }

    public function test_tenant_on_the_legacy_seeder_chart_is_skipped(): void
    {
        ChartOfAccount::where('code', '1200')->update(['subtype' => 'current_asset', 'name' => 'Accounts Receivable']);
        $before = $this->snapshot();

        $this->artisan('accounting:repair-gl-mapping', ['--apply' => true])
            ->expectsOutput('Nothing to fix.')
            ->assertSuccessful();

        $this->assertSame($before, $this->snapshot());
    }

    private function entry(string $number, ?string $refType, ?int $refId, bool $system, array $lines, ?string $refNumber = null): void
    {
        $entry = JournalEntry::create([
            'tenant_id' => $this->tenant->id,
            'number' => $number,
            'date' => '2026-06-30',
            'description' => $number,
            'reference_type' => $refType,
            'reference_id' => $refId,
            'reference_number' => $refNumber,
            'status' => 'posted',
            'is_system_generated' => $system,
            'posted_at' => now(),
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

    /** @return list<string> account codes of an entry's lines, in line order */
    private function codes(string $number): array
    {
        return DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->join('chart_of_accounts', 'chart_of_accounts.id', '=', 'journal_lines.account_id')
            ->where('journal_entries.number', $number)
            ->orderBy('journal_lines.id')
            ->pluck('chart_of_accounts.code')
            ->map(fn ($c) => (string) $c)
            ->all();
    }

    private function balance(string $code): float
    {
        $id = ChartOfAccount::where('code', $code)->value('id');

        return (float) JournalLine::where('account_id', $id)->where('type', 'debit')->sum('amount')
            - (float) JournalLine::where('account_id', $id)->where('type', 'credit')->sum('amount');
    }

    private function snapshot(): array
    {
        return JournalLine::orderBy('id')->pluck('account_id', 'id')->all();
    }
}
