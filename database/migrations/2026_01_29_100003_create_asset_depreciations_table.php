<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('asset_depreciations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('asset_id')->constrained('assets')->cascadeOnDelete();

            // Depreciation Period
            $table->date('depreciation_date');
            $table->integer('period_year');
            $table->integer('period_month');

            // Values
            $table->decimal('opening_book_value', 15, 2);
            $table->decimal('depreciation_amount', 15, 2);
            $table->decimal('accumulated_depreciation', 15, 2);
            $table->decimal('closing_book_value', 15, 2);

            // Method used
            $table->enum('depreciation_method', ['straight_line', 'declining_balance', 'sum_of_years']);

            // Journal Entry Reference
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();

            // Status
            $table->enum('status', ['draft', 'posted', 'reversed'])->default('draft');
            $table->date('posted_at')->nullable();

            // Notes
            $table->text('notes')->nullable();

            // Tracking
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['asset_id', 'period_year', 'period_month']);
            $table->index(['tenant_id', 'depreciation_date']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'period_year', 'period_month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_depreciations');
    }
};
