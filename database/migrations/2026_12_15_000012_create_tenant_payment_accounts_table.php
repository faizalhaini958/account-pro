<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * G4-01: a company's own CHIP account (DG-1: money goes straight to the company; Buku Kira never
 * holds funds). One per company and provider. The API key is encrypted by the model cast and never
 * leaves the server. `uuid` goes in the webhook URL (G4-04), never the numeric id.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_payment_accounts', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 20);                 // chip
            $table->string('brand_id', 100);
            $table->text('api_key');                        // encrypted cast
            $table->string('api_key_last4', 4);
            $table->text('public_key')->nullable();         // PEM from GET /public_key/, for callbacks
            $table->boolean('is_sandbox')->default(false);
            $table->foreignId('clearing_bank_account_id')->nullable()->constrained('bank_accounts')->nullOnDelete();
            $table->json('payment_methods')->nullable();    // as reported by CHIP at the last check
            $table->string('status', 12);                   // active, disabled, error
            $table->dateTime('last_checked_at')->nullable();
            $table->string('last_error', 1000)->nullable();
            $table->foreignId('connected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'provider']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_payment_accounts');
    }
};
