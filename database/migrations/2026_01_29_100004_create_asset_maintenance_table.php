<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('asset_maintenances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('asset_id')->constrained('assets')->cascadeOnDelete();

            // Maintenance Details
            $table->date('maintenance_date');
            $table->enum('maintenance_type', ['preventive', 'corrective', 'emergency', 'upgrade', 'inspection']);
            $table->string('title');
            $table->text('description')->nullable();

            // Cost
            $table->decimal('cost', 15, 2)->default(0);
            $table->foreignId('supplier_id')->nullable()->constrained('suppliers')->nullOnDelete();
            $table->string('invoice_reference')->nullable();

            // Schedule
            $table->date('next_maintenance_date')->nullable();
            $table->integer('maintenance_interval_days')->nullable();

            // Status
            $table->enum('status', ['scheduled', 'in_progress', 'completed', 'cancelled'])->default('completed');

            // Journal Entry (if costs are capitalized or expensed)
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->boolean('capitalize_cost')->default(false)->comment('If true, adds to asset value');

            // Notes & Attachments
            $table->text('notes')->nullable();
            $table->json('attachments')->nullable();

            // Tracking
            $table->foreignId('performed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['tenant_id', 'asset_id']);
            $table->index(['tenant_id', 'maintenance_date']);
            $table->index(['tenant_id', 'next_maintenance_date']);
            $table->index(['tenant_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_maintenances');
    }
};
