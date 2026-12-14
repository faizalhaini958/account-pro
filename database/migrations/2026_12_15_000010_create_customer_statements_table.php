<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * G3-02: a Statement of Account as it was sent. The figures are frozen in `data` so a shared link
 * (and the emailed PDF) keeps showing what the customer was sent, even after later receipts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_statements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->date('period_from');
            $table->date('period_to');
            $table->string('format', 12);           // activity, open_items
            $table->string('locale', 5);            // ms, en
            $table->decimal('closing_balance', 15, 2);
            $table->json('data');                   // CustomerStatementBuilder::build() output
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete(); // null = scheduler
            $table->timestamps();

            $table->index(['tenant_id', 'customer_id', 'period_to']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_statements');
    }
};
