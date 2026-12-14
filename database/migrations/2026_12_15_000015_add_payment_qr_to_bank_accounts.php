<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * G4-06: the payment QR a company's bank gave it (e.g. DuitNow QR), uploaded as an image and printed
 * beside that account's details on invoices and the public invoice page. Stored as uploaded; not
 * decoded or validated (that is G1-01, deferred).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_accounts', function (Blueprint $table) {
            $table->string('payment_qr_path')->nullable()->after('show_on_documents');
            $table->string('payment_qr_label', 60)->nullable()->after('payment_qr_path');
        });
    }

    public function down(): void
    {
        Schema::table('bank_accounts', function (Blueprint $table) {
            $table->dropColumn(['payment_qr_path', 'payment_qr_label']);
        });
    }
};
