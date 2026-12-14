<?php

use Database\Seeders\EmailTemplateSeeder;
use Illuminate\Database\Migrations\Migration;

/**
 * The platform email templates (verify-email, reset-password, subscription,
 * invoice and e-Invoice mails) were only in EmailTemplateSeeder, which
 * DatabaseSeeder never called, so deployed databases had none and every mail
 * fell back to its Blade view. Insert the missing ones; templates an admin
 * has already created or edited are left untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        EmailTemplateSeeder::seedMissing();
    }

    public function down(): void
    {
        // Data seed only; templates may have been edited since, so they are kept.
    }
};
