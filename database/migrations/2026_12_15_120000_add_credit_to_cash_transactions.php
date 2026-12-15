<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A cash receipt can be sold on credit (hutang): the customer owes the total, which is
 * collected later in one or more payments recorded against the receipt.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cash_transactions', function (Blueprint $table) {
            // An enum cannot take 'credit' without listing every value again; a string can.
            $table->string('payment_method', 30)->default('cash')->change();
            $table->decimal('amount_paid', 15, 2)->default(0)->after('total');
        });

        Schema::create('cash_transaction_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('cash_transaction_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->decimal('amount', 15, 2);
            $table->string('payment_method', 30)->default('cash');
            $table->foreignId('bank_account_id')->nullable()->constrained()->nullOnDelete();
            $table->string('reference_number')->nullable();
            $table->text('notes')->nullable();
            $table->enum('status', ['posted', 'void'])->default('posted');
            $table->foreignId('journal_entry_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['tenant_id', 'cash_transaction_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_transaction_payments');

        Schema::table('cash_transactions', function (Blueprint $table) {
            $table->dropColumn('amount_paid');
        });
    }
};
