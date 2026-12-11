<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P2-06: invoices track credit notes separately from payments, and (decision D5)
 * credit notes post to a contra-revenue account 4900 Sales Returns & Allowances.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('invoices', 'credited_amount')) {
            Schema::table('invoices', function (Blueprint $table) {
                $table->decimal('credited_amount', 15, 2)->default(0)->after('paid_amount');
            });
        }

        // Add 4900 to every tenant that doesn't have that code yet, and map it.
        DB::table('tenants')->orderBy('id')->each(function ($tenant) {
            $exists = DB::table('chart_of_accounts')->where('tenant_id', $tenant->id)->where('code', '4900')->first();

            if (! $exists) {
                $parentId = DB::table('chart_of_accounts')->where('tenant_id', $tenant->id)->where('code', '4000')->whereNull('deleted_at')->value('id');
                DB::table('chart_of_accounts')->insert([
                    'tenant_id' => $tenant->id,
                    'code' => '4900',
                    'name' => 'Sales Returns & Allowances',
                    'type' => 'income',
                    'subtype' => 'discount',
                    'parent_id' => $parentId,
                    'normal_balance' => 'debit',
                    'description' => 'Contra-revenue: credit notes issued to customers.',
                    'is_system' => false,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            } elseif ($exists->deleted_at !== null || $exists->name !== 'Sales Returns & Allowances') {
                return; // code taken by something else: leave unmapped, credit notes fall back to the sales account
            }

            $settings = json_decode($tenant->settings ?? '', true) ?: [];
            if (empty($settings['gl']['sales_returns_account'])) {
                $settings['gl']['sales_returns_account'] = '4900';
                DB::table('tenants')->where('id', $tenant->id)->update(['settings' => json_encode($settings)]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn('credited_amount');
        });
        // 4900 accounts are kept: they may already carry credit-note postings.
    }
};
