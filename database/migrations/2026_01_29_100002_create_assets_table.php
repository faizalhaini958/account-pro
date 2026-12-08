<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();

            // Basic Info
            $table->string('asset_code', 30);
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('serial_number')->nullable();
            $table->string('model')->nullable();
            $table->string('manufacturer')->nullable();
            $table->string('barcode')->nullable();

            // Classification
            $table->foreignId('asset_category_id')->nullable()->constrained('asset_categories')->nullOnDelete();
            $table->foreignId('asset_location_id')->nullable()->constrained('asset_locations')->nullOnDelete();

            // Purchase/Acquisition Info
            $table->date('purchase_date');
            $table->date('in_service_date')->nullable()->comment('Date asset was put into service');
            $table->decimal('purchase_cost', 15, 2);
            $table->foreignId('supplier_id')->nullable()->constrained('suppliers')->nullOnDelete();
            $table->string('purchase_invoice_no')->nullable();
            $table->string('warranty_expiry')->nullable();

            // Depreciation Settings
            $table->enum('depreciation_method', ['straight_line', 'declining_balance', 'sum_of_years', 'none'])->default('straight_line');
            $table->integer('useful_life_months');
            $table->decimal('salvage_value', 15, 2)->default(0);
            $table->decimal('depreciation_rate', 5, 2)->nullable()->comment('For declining balance method');

            // Current Values
            $table->decimal('accumulated_depreciation', 15, 2)->default(0);
            $table->decimal('current_book_value', 15, 2)->comment('Cost - Accumulated Depreciation');
            $table->date('last_depreciation_date')->nullable();

            // GL Accounts (override category defaults)
            $table->foreignId('asset_account_id')->nullable()->constrained('chart_of_accounts')->nullOnDelete();
            $table->foreignId('depreciation_account_id')->nullable()->constrained('chart_of_accounts')->nullOnDelete();
            $table->foreignId('accumulated_depreciation_account_id')->nullable()->constrained('chart_of_accounts')->nullOnDelete();

            // Assignment
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->string('assigned_department')->nullable();

            // Status
            $table->enum('status', ['active', 'inactive', 'disposed', 'sold', 'written_off', 'fully_depreciated'])->default('active');

            // Disposal Info
            $table->date('disposal_date')->nullable();
            $table->decimal('disposal_amount', 15, 2)->nullable();
            $table->enum('disposal_method', ['sold', 'scrapped', 'donated', 'traded_in', 'stolen', 'other'])->nullable();
            $table->text('disposal_notes')->nullable();
            $table->foreignId('disposal_journal_id')->nullable()->constrained('journal_entries')->nullOnDelete();

            // Attachments & Notes
            $table->text('notes')->nullable();
            $table->json('attachments')->nullable();

            // Tracking
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['tenant_id', 'asset_code']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'asset_category_id']);
            $table->index(['tenant_id', 'asset_location_id']);
            $table->index(['tenant_id', 'purchase_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assets');
    }
};
