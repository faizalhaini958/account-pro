<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('asset_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('code', 20);
            $table->string('name');
            $table->text('description')->nullable();
            $table->enum('depreciation_method', ['straight_line', 'declining_balance', 'sum_of_years', 'none'])->default('straight_line');
            $table->integer('useful_life_years')->nullable()->comment('Default useful life in years');
            $table->decimal('depreciation_rate', 5, 2)->nullable()->comment('For declining balance method');
            $table->decimal('salvage_value_percent', 5, 2)->default(0)->comment('Default salvage value as percentage of cost');
            $table->foreignId('asset_account_id')->nullable()->constrained('chart_of_accounts')->nullOnDelete()->comment('Asset GL account');
            $table->foreignId('depreciation_account_id')->nullable()->constrained('chart_of_accounts')->nullOnDelete()->comment('Depreciation expense account');
            $table->foreignId('accumulated_depreciation_account_id')->nullable()->constrained('chart_of_accounts')->nullOnDelete()->comment('Accumulated depreciation account');
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['tenant_id', 'code']);
            $table->index(['tenant_id', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_categories');
    }
};
