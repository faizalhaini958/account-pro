<?php

namespace Tests\Feature;

use App\Models\JournalEntry;
use App\Models\Tenant;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RestoreVoidedReversalEntriesTest extends TestCase
{
    use \Tests\Concerns\AssertsBooksBalance;
    use RefreshDatabase;

    public function test_dry_run_changes_nothing_and_apply_restores_only_entries_with_a_reversal(): void
    {
        $tenant = Tenant::factory()->create();
        TenantContext::setTenant($tenant);
        $base = ['date' => now(), 'status' => 'void', 'reference_type' => 'App\\Models\\Invoice'];

        $withReversal = JournalEntry::create($base + ['number' => 'JE-1', 'reference_id' => 1]);
        JournalEntry::create(['number' => 'JE-2', 'reference_number' => 'REV-JE-1', 'status' => 'posted', 'date' => now(), 'reference_type' => 'App\\Models\\Invoice', 'reference_id' => 1]);
        $withoutReversal = JournalEntry::create($base + ['number' => 'JE-3', 'reference_id' => 2]);

        $this->artisan('accounting:restore-voided-reversals')->assertSuccessful();
        $this->assertEquals('void', $withReversal->fresh()->status);

        $this->artisan('accounting:restore-voided-reversals', ['--apply' => true])->assertSuccessful();
        $this->assertEquals('posted', $withReversal->fresh()->status);
        $this->assertEquals('void', $withoutReversal->fresh()->status);
    }
}
