<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * PostingService never set `is_system_generated`, so entries posted from invoices,
 * receipts and cash transactions looked manual (and could be edited/deleted as
 * manual journals). Manual journals never carry a reference_type, so that column
 * identifies system entries.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('journal_entries')
            ->whereNotNull('reference_type')
            ->where('is_system_generated', false)
            ->update(['is_system_generated' => true]);
    }

    public function down(): void
    {
        // Not reversible without knowing which rows were wrong before; leave flags as they are.
    }
};
