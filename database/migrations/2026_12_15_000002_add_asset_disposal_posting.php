<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Asset disposal posts a journal entry. The asset records which account received the
 * proceeds (disposal_account_id). The gain to 4310 and its loss to 6340. Add both to every tenant
 * that doesn't use those codes yet. Where a code is taken, the posting falls back to
 * 4300 Other Income / 6900 Miscellaneous Expense.
 */
return new class extends Migration
{
    private const ACCOUNTS = [
        ['code' => '4310', 'name' => 'Gain on Disposal of Fixed Assets', 'type' => 'income', 'parent' => '4000', 'normal_balance' => 'credit'],
        ['code' => '6340', 'name' => 'Loss on Disposal of Fixed Assets', 'type' => 'expense', 'parent' => '6000', 'normal_balance' => 'debit'],
    ];

    public function up(): void
    {
        if (! Schema::hasColumn('assets', 'disposal_account_id')) {
            Schema::table('assets', function (Blueprint $table) {
                $table->foreignId('disposal_account_id')->nullable()->after('disposal_amount')
                    ->constrained('chart_of_accounts')->nullOnDelete();
            });
        }

        DB::table('tenants')->orderBy('id')->each(function ($tenant) {
            // Tenants without a chart get the full default chart when they seed one.
            if (! DB::table('chart_of_accounts')->where('tenant_id', $tenant->id)->exists()) {
                return;
            }

            foreach (self::ACCOUNTS as $account) {
                if (DB::table('chart_of_accounts')->where('tenant_id', $tenant->id)->where('code', $account['code'])->exists()) {
                    continue;
                }

                DB::table('chart_of_accounts')->insert([
                    'tenant_id' => $tenant->id,
                    'code' => $account['code'],
                    'name' => $account['name'],
                    'type' => $account['type'],
                    'subtype' => 'other',
                    'parent_id' => DB::table('chart_of_accounts')->where('tenant_id', $tenant->id)
                        ->where('code', $account['parent'])->whereNull('deleted_at')->value('id'),
                    'normal_balance' => $account['normal_balance'],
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
        Schema::table('assets', function (Blueprint $table) {
            $table->dropConstrainedForeignId('disposal_account_id');
        });
        // 4310 / 6340 are kept: they may already carry disposal postings.
    }
};
