<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        foreach (['delivery_orders', 'asset_locations'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->string('city', 100)->nullable();
                $table->string('state', 100)->nullable();
                $table->string('country', 100)->default('Malaysia');
            });
        }
    }

    public function down(): void
    {
        foreach (['delivery_orders', 'asset_locations'] as $tableName) {
            Schema::table($tableName, fn (Blueprint $table) => $table->dropColumn(['city', 'state', 'country']));
        }
    }
};
