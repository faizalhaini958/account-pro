<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * G2-02: reminder schedule, per-customer channel and language, per-company wording, and the
 * WhatsApp reminder tasks that G2-03 shows to the user.
 *
 * - `invoices.reminder_offset`: the schedule offset (days from the due date, may be negative) of the
 *   last reminder handled. Replaces `reminder_level`, which only held 7/14/30 and can't hold −3.
 *   `reminder_level` is copied across and then no longer written.
 * - Companies that already had reminders switched on keep the 7/14/30 schedule their settings screen
 *   promised; new schedules default to DG-12 (−3, 0, 7, 14, 30).
 * - The platform `email_templates` row `payment-reminder` was never used by the reminder mail; it is
 *   removed so there is one source of wording (message_templates + lang/{ms,en}/templates.php).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('message_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('key', 40);       // invoice_share, invoice_paid, reminder_before_due, reminder_due, reminder_overdue
            $table->string('channel', 20);   // email, whatsapp
            $table->string('locale', 5);     // ms, en
            $table->string('subject', 200)->nullable();
            $table->text('body');
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'key', 'channel', 'locale'], 'message_templates_unique');
        });

        Schema::create('reminder_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->smallInteger('offset');               // schedule offset reached (days from due date)
            $table->date('due_on');                       // the day the reminder fell due
            $table->string('status', 20)->default('open'); // open, sent, skipped
            $table->string('skip_reason')->nullable();
            $table->foreignId('delivery_id')->nullable()->constrained('document_deliveries')->nullOnDelete();
            $table->foreignId('actioned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('actioned_at')->nullable();
            $table->timestamps();

            $table->unique(['invoice_id', 'offset']);
            $table->index(['tenant_id', 'status', 'due_on']);
        });

        Schema::table('customers', function (Blueprint $table) {
            // null = automatic: email if the customer has one, else WhatsApp if they have a number.
            $table->string('reminder_channel', 10)->nullable()->after('mobile');
            // null = the company's document language (G0-03 adds the rest of document language).
            $table->string('preferred_locale', 5)->nullable()->after('reminder_channel');
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->smallInteger('reminder_offset')->nullable()->after('reminder_level');
        });

        DB::table('invoices')->where('reminder_level', '>', 0)->update(['reminder_offset' => DB::raw('reminder_level')]);

        DB::table('tenants')->select(['id', 'settings'])->orderBy('id')->each(function ($tenant) {
            $settings = json_decode($tenant->settings ?? '[]', true) ?: [];
            if (data_get($settings, 'reminders.payment_reminders') && ! data_get($settings, 'reminders.schedule')) {
                data_set($settings, 'reminders.schedule', [7, 14, 30]);
                DB::table('tenants')->where('id', $tenant->id)->update(['settings' => json_encode($settings)]);
            }
        });

        if (Schema::hasTable('email_templates')) {
            DB::table('email_templates')->where('key', 'payment-reminder')->delete();
        }
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn('reminder_offset');
        });

        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn(['reminder_channel', 'preferred_locale']);
        });

        Schema::dropIfExists('reminder_tasks');
        Schema::dropIfExists('message_templates');
        // The tenants' schedule setting is left in place (harmless); the email_templates row is not restored.
    }
};
