<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * G0-02: who recorded a receipt. `manual` = a user on the receipt form (every existing row);
 * `chip` = recorded automatically from a CHIP online payment (G4-04).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('receipts', function (Blueprint $table) {
            $table->string('source', 20)->default('manual')->after('payment_method');
        });
    }

    public function down(): void
    {
        Schema::table('receipts', function (Blueprint $table) {
            $table->dropColumn('source');
        });
    }
};
