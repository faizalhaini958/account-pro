<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * G0-05: what was sent to a customer, how and by whom (email, customer link; WhatsApp in G2-01,
 * reminders in G2-02, statements and demand letters in G3). "Sent" is derived from these rows;
 * invoices have no sent status of their own.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->morphs('deliverable');
            $table->string('channel', 20);        // email, link, whatsapp, print
            $table->string('purpose', 20);        // invoice, reminder, statement, demand
            $table->string('recipient')->nullable();
            $table->foreignId('share_id')->nullable()->constrained('document_shares')->nullOnDelete();
            $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete(); // null = system
            $table->string('status', 20);         // queued, sent, failed, opened_wa
            $table->dateTime('sent_at')->nullable();
            $table->text('error')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'deliverable_type', 'deliverable_id'], 'document_deliveries_tenant_deliverable_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_deliveries');
    }
};
