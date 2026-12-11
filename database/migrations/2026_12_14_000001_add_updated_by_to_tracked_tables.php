<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Found by the P4-07 route smoke test: these models use TracksUser, which sets created_by AND
 * updated_by, but their tables only had created_by. Saving one while signed in failed with
 * "Unknown column 'updated_by'" (e.g. preparing an e-invoice from the app).
 */
return new class extends Migration
{
    private const TABLES = ['einvoice_documents', 'einvoice_batches', 'bank_statements', 'inventory_movements', 'payment_vouchers'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            if (Schema::hasTable($name) && ! Schema::hasColumn($name, 'updated_by')) {
                Schema::table($name, function (Blueprint $table) {
                    $table->foreignId('updated_by')->nullable()->after('created_by')->constrained('users')->nullOnDelete();
                });
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            if (Schema::hasTable($name) && Schema::hasColumn($name, 'updated_by')) {
                Schema::table($name, function (Blueprint $table) {
                    $table->dropConstrainedForeignId('updated_by');
                });
            }
        }
    }
};
