<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P1-05: these tables still had a global UNIQUE(number), so the second company's
 * first EXP-00001 / BILL-… / PV-… / CS-… failed with a duplicate-key error.
 * Same change as 2026_01_19_061716 made for invoices, quotations, etc.
 *
 * down() restores the global index and fails if two tenants already share a number.
 */
return new class extends Migration
{
    private array $tables = ['expenses', 'purchase_invoices', 'supplier_payments', 'cash_transactions', 'payment_vouchers'];

    public function up(): void
    {
        foreach ($this->tables as $t) {
            if (! Schema::hasTable($t)) {
                continue;
            }

            $indexes = collect(Schema::getIndexes($t))->pluck('name');

            Schema::table($t, function (Blueprint $table) use ($t, $indexes) {
                if ($indexes->contains("{$t}_number_unique")) {
                    $table->dropUnique("{$t}_number_unique");
                }
                if (! $indexes->contains("{$t}_tenant_id_number_unique")) {
                    $table->unique(['tenant_id', 'number'], "{$t}_tenant_id_number_unique");
                }
            });
        }
    }

    public function down(): void
    {
        foreach ($this->tables as $t) {
            if (! Schema::hasTable($t)) {
                continue;
            }

            $indexes = collect(Schema::getIndexes($t))->pluck('name');

            Schema::table($t, function (Blueprint $table) use ($t, $indexes) {
                if ($indexes->contains("{$t}_tenant_id_number_unique")) {
                    $table->dropUnique("{$t}_tenant_id_number_unique");
                }
                if (! $indexes->contains("{$t}_number_unique")) {
                    $table->unique('number', "{$t}_number_unique");
                }
            });
        }
    }
};
