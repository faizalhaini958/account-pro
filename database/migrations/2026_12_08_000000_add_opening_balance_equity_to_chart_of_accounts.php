<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chart_of_accounts', function (Blueprint $table) {
            $table->enum('normal_balance', ['debit', 'credit'])->nullable()->after('opening_balance_type');
        });

        $description = 'Temporary account for opening balances migrated from the previous accounting system.';

        DB::table('tenants')->select('id')->orderBy('id')->chunkById(500, function ($tenants) use ($description) {
            foreach ($tenants as $tenant) {
                // Include soft-deleted accounts: their codes still occupy the tenant's unique key.
                if (DB::table('chart_of_accounts')
                    ->where('tenant_id', $tenant->id)
                    ->where('code', '3900')
                    ->exists()) {
                    continue;
                }

                DB::table('chart_of_accounts')->insertOrIgnore([
                    'tenant_id' => $tenant->id,
                    'code' => '3900',
                    'name' => 'Opening Balance Equity',
                    'type' => 'equity',
                    'subtype' => 'equity',
                    'description' => $description,
                    'opening_balance' => 0,
                    'opening_balance_type' => 'credit',
                    'normal_balance' => 'credit',
                    'is_system' => false,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });
    }

    public function down(): void
    {
        // Keep accounts because users may have posted journal entries to them.
        Schema::table('chart_of_accounts', function (Blueprint $table) {
            $table->dropColumn('normal_balance');
        });
    }
};
