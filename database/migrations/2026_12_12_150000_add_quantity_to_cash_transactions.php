<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A cash sale of a stock product must take the units out of stock (and post COGS).
 * Existing cash sales with a product are treated as quantity 1.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cash_transactions', function (Blueprint $table) {
            $table->decimal('quantity', 15, 2)->nullable()->after('product_id');
        });

        DB::table('cash_transactions')->whereNotNull('product_id')->update(['quantity' => 1]);
    }

    public function down(): void
    {
        Schema::table('cash_transactions', function (Blueprint $table) {
            $table->dropColumn('quantity');
        });
    }
};
