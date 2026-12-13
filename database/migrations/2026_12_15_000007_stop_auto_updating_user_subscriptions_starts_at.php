<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * user_subscriptions.starts_at was created as a NOT NULL TIMESTAMP with no default. On MariaDB/MySQL
 * with explicit_defaults_for_timestamp off, such a column silently gets
 * `DEFAULT current_timestamp() ON UPDATE current_timestamp()`, so every update to a subscription
 * (renewal, expiry, cancellation, plan change) reset its start date to the time of the update.
 *
 * Redefining it with an explicit DEFAULT CURRENT_TIMESTAMP and no ON UPDATE stops that. Existing
 * values are kept as they are (already-overwritten dates cannot be recovered reliably).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_subscriptions', function (Blueprint $table) {
            $table->timestamp('starts_at')->useCurrent()->change();
        });
    }

    public function down(): void
    {
        // Nothing to undo: the old ON UPDATE behaviour was a bug, not a definition worth restoring.
    }
};
