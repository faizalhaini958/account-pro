<?php

namespace Tests\Feature;

use App\Models\ChartOfAccount;
use App\Models\Tenant;
use Database\Seeders\ChartOfAccountSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Tests\TestCase;

class OpeningBalanceEquityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', ':memory:');
        DB::purge('sqlite');

        Schema::create('tenants', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->nullable();
            $table->json('settings')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('chart_of_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id');
            $table->string('code');
            $table->string('name');
            $table->string('type');
            $table->string('subtype')->nullable();
            $table->foreignId('parent_id')->nullable();
            $table->text('description')->nullable();
            $table->decimal('opening_balance', 15, 2)->default(0);
            $table->string('opening_balance_type')->default('debit');
            $table->boolean('is_system')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['tenant_id', 'code']);
        });
    }

    public function test_backfill_adds_only_missing_accounts_and_preserves_occupied_codes(): void
    {
        DB::table('tenants')->insert([
            ['id' => 1, 'name' => 'Missing'],
            ['id' => 2, 'name' => 'Occupied'],
            ['id' => 3, 'name' => 'Soft Deleted'],
        ]);
        DB::table('chart_of_accounts')->insert([
            ['tenant_id' => 2, 'code' => '3900', 'name' => 'Custom Equity', 'type' => 'equity', 'deleted_at' => null],
            ['tenant_id' => 3, 'code' => '3900', 'name' => 'Archived Equity', 'type' => 'equity', 'deleted_at' => now()],
        ]);

        $migration = require base_path('database/migrations/2026_12_08_000000_add_opening_balance_equity_to_chart_of_accounts.php');
        $migration->up();

        $this->assertDatabaseHas('chart_of_accounts', [
            'tenant_id' => 1,
            'code' => '3900',
            'name' => 'Opening Balance Equity',
            'type' => 'equity',
            'normal_balance' => 'credit',
            'opening_balance_type' => 'credit',
            'description' => 'Temporary account for opening balances migrated from the previous accounting system.',
        ]);
        $this->assertSame(3, DB::table('chart_of_accounts')->where('code', '3900')->count());
        $this->assertSame('Custom Equity', DB::table('chart_of_accounts')->where('tenant_id', 2)->value('name'));
        $this->assertSame('Archived Equity', DB::table('chart_of_accounts')->where('tenant_id', 3)->value('name'));
    }

    public function test_new_tenant_gets_opening_balance_equity(): void
    {
        $migration = require base_path('database/migrations/2026_12_08_000000_add_opening_balance_equity_to_chart_of_accounts.php');
        $migration->up();

        $tenant = Tenant::create(['name' => 'New Company', 'slug' => 'new-company']);
        // P3-14: tenant-scoped reads need a company in context.
        $account = \App\Services\TenantContext::run($tenant, fn () => ChartOfAccount::where('code', '3900')->firstOrFail());

        $this->assertSame('Opening Balance Equity', $account->name);
        $this->assertSame('equity', $account->type);
        $this->assertSame('credit', $account->normal_balance);
        $this->assertSame('credit', $account->opening_balance_type);
        $this->assertSame('Temporary account for opening balances migrated from the previous accounting system.', $account->description);
    }

    public function test_seeder_does_not_reuse_a_soft_deleted_3900_code(): void
    {
        $migration = require base_path('database/migrations/2026_12_08_000000_add_opening_balance_equity_to_chart_of_accounts.php');
        $migration->up();

        DB::table('tenants')->insert(['id' => 1, 'name' => 'Existing Company']);
        DB::table('chart_of_accounts')->insert([
            'tenant_id' => 1,
            'code' => '3900',
            'name' => 'Archived Custom Equity',
            'type' => 'equity',
            'deleted_at' => now(),
        ]);

        (new ChartOfAccountSeeder())->run();

        $this->assertSame(1, DB::table('chart_of_accounts')->where('tenant_id', 1)->where('code', '3900')->count());
        $this->assertSame('Archived Custom Equity', DB::table('chart_of_accounts')->where('tenant_id', 1)->where('code', '3900')->value('name'));
    }
}
