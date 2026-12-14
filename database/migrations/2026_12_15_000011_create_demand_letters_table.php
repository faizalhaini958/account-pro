<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * G3-03: Letters of Demand (Surat Tuntutan). An issued letter is evidence: its invoices, amount,
 * wording inputs and the rendered PDF are stored at issue and never change. Only the status moves
 * (issued → settled when the invoices are paid, or withdrawn by the company).
 *
 * customers.in_dispute: a customer the company is in dispute with gets no demand letter.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('demand_letters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('number', 30);
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->date('issued_on');
            $table->date('deadline_on');
            $table->decimal('amount', 15, 2);
            $table->json('invoices');               // [{id, number, date, due_date, total, outstanding, days_overdue}]
            $table->json('details');                // customer, payment accounts, interest, signatory, deadline_days
            $table->string('locale', 5);
            $table->string('status', 12)->default('issued'); // issued, settled, withdrawn
            $table->string('pdf_path');
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('settled_at')->nullable();
            $table->dateTime('withdrawn_at')->nullable();
            $table->foreignId('withdrawn_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('withdraw_reason', 500)->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'number']);
            $table->index(['tenant_id', 'customer_id', 'status']);
        });

        Schema::table('customers', function (Blueprint $table) {
            $table->boolean('in_dispute')->default(false)->after('is_active');
            $table->string('dispute_note', 500)->nullable()->after('in_dispute');
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn(['in_dispute', 'dispute_note']);
        });
        Schema::dropIfExists('demand_letters');
    }
};
