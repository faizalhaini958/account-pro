<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P2-09 / P2-12: every stock movement points at the document that caused it, a
 * stock-out records which FIFO layers it consumed (so a void can put them back at
 * the original cost), and a movement can only be reversed once. Unit costs keep 4
 * decimals so SST spread over units (D2) does not lose cents.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->decimal('unit_cost', 15, 4)->change();
            $table->string('source_type')->nullable()->after('reference');
            $table->unsignedBigInteger('source_id')->nullable()->after('source_type');
            $table->json('cost_breakdown')->nullable()->after('source_id');
            $table->timestamp('reversed_at')->nullable()->after('cost_breakdown');
            $table->index(['source_type', 'source_id']);
        });

        Schema::table('purchase_invoice_items', function (Blueprint $table) {
            // Non-stock lines can name the account to expense; otherwise the product/COGS account is used.
            $table->foreignId('expense_account_id')->nullable()->after('product_id')->constrained('chart_of_accounts')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('purchase_invoice_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('expense_account_id');
        });

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropIndex(['source_type', 'source_id']);
            $table->dropColumn(['source_type', 'source_id', 'cost_breakdown', 'reversed_at']);
            $table->decimal('unit_cost', 15, 2)->change();
        });
    }
};
