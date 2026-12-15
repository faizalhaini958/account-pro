<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Only the unchanged default label is updated; tenant-customized names stay intact.
        DB::table('chart_of_accounts')
            ->where('code', '1102')
            ->where('name', 'Cash at Bank - Operating Account')
            ->update(['name' => 'Cash at Bank - Current Account']);
    }

    public function down(): void
    {
        // Keep user-visible names on rollback: some tenants may have chosen this label themselves.
    }
};
