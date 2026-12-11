<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Creating an asset posts its purchase (AssetAcquisitionPostingRule):
 * - acquisition_method: paid (Cr acquisition_account_id), opening (Cr 3900) or
 *   recorded (already in the ledger through a purchase invoice / expense: no entry).
 *   Null on assets created before this change, which posted nothing.
 * - acquisition_journal_id: the entry, when one was posted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assets', function (Blueprint $table) {
            $table->string('acquisition_method', 10)->nullable()->after('purchase_invoice_no');
            $table->foreignId('acquisition_account_id')->nullable()->after('acquisition_method')
                ->constrained('chart_of_accounts')->nullOnDelete();
            $table->foreignId('acquisition_journal_id')->nullable()->after('acquisition_account_id')
                ->constrained('journal_entries')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('assets', function (Blueprint $table) {
            $table->dropConstrainedForeignId('acquisition_journal_id');
            $table->dropConstrainedForeignId('acquisition_account_id');
            $table->dropColumn('acquisition_method');
        });
    }
};
