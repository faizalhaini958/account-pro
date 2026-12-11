<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P3-08: remember which reminders were sent, so a missed scheduler day catches up once
 * instead of sending nothing, and a reminder is never sent twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            // Highest overdue milestone (7 / 14 / 30 days) already reminded; 0 = none.
            $table->unsignedSmallInteger('reminder_level')->default(0)->after('outstanding_amount');
            $table->timestamp('last_reminder_sent_at')->nullable()->after('reminder_level');
        });

        Schema::table('user_subscriptions', function (Blueprint $table) {
            // Smallest "days left" milestone (7 / 3 / 1) already reminded; null = none.
            $table->unsignedSmallInteger('trial_reminder_days_sent')->nullable()->after('trial_ends_at');
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn(['reminder_level', 'last_reminder_sent_at']);
        });

        Schema::table('user_subscriptions', function (Blueprint $table) {
            $table->dropColumn('trial_reminder_days_sent');
        });
    }
};
