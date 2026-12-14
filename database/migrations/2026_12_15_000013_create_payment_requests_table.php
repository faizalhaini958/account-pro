<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * G4-03: one CHIP purchase for one invoice (DG-2: the full outstanding amount). Created when the
 * customer presses Pay now on the public page; marked paid only by the signed webhook (G4-04),
 * never by the redirect back.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            $table->foreignId('payment_account_id')->constrained('tenant_payment_accounts')->cascadeOnDelete();
            $table->foreignId('share_id')->nullable()->constrained('document_shares')->nullOnDelete();
            $table->string('provider_purchase_id', 100)->unique();
            $table->unsignedBigInteger('amount_cents');
            $table->char('currency', 3)->default('MYR');
            $table->string('status', 15);   // created, paid, failed, expired, cancelled, needs_review
            $table->string('checkout_url', 500);
            $table->dateTime('expires_at');
            $table->dateTime('paid_at')->nullable();
            $table->string('payment_method', 30)->nullable();
            $table->foreignId('receipt_id')->nullable()->constrained('receipts')->nullOnDelete();
            $table->json('last_payload')->nullable();
            $table->timestamps();

            $table->index(['invoice_id', 'status']);
            $table->index(['payment_account_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_requests');
    }
};
