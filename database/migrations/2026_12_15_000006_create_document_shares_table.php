<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * G0-04: public, expiring, revocable links to a document (/d/{token}). Only the SHA-256 hash of the
 * token is stored; the link itself is shown once, when it is created.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_shares', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->morphs('shareable');
            $table->char('token_hash', 64)->unique();
            // dateTime, not timestamp: MySQL/MariaDB without explicit_defaults_for_timestamp give the
            // first NOT NULL timestamp column ON UPDATE CURRENT_TIMESTAMP, which would expire a link on
            // its first view-count update.
            $table->dateTime('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('view_count')->default(0);
            $table->timestamp('first_viewed_at')->nullable();
            $table->timestamp('last_viewed_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'shareable_type', 'shareable_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_shares');
    }
};
