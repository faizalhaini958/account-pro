<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * G0-01: invoices printed a hard-coded "Maybank / 1234567890" account. Bank accounts now carry a
 * "print on documents" flag and an optional account holder name.
 *
 * Backfill: a company with exactly one active bank account (ignoring cash-like accounts such as
 * "Petty Cash" / "Tunai") gets that account flagged, so its invoices keep showing payment details.
 * Every other company prints none until it ticks an account.
 */
return new class extends Migration
{
    public const CASH_LIKE = ['cash', 'tunai', 'petty', 'runcit'];

    public function up(): void
    {
        Schema::table('bank_accounts', function (Blueprint $table) {
            $table->boolean('show_on_documents')->default(false)->after('is_active');
            $table->string('account_holder_name', 150)->nullable()->after('account_number');
        });

        $this->backfill();
    }

    public function backfill(): int
    {
        $candidates = DB::table('bank_accounts')
            ->whereNull('deleted_at')
            ->where('is_active', true)
            ->get(['id', 'tenant_id', 'name', 'bank_name'])
            ->reject(function ($account) {
                $label = strtolower($account->name.' '.$account->bank_name);

                foreach (self::CASH_LIKE as $word) {
                    if (str_contains($label, $word)) {
                        return true;
                    }
                }

                return false;
            })
            ->groupBy('tenant_id')
            ->filter(fn ($accounts) => $accounts->count() === 1)
            ->map(fn ($accounts) => $accounts->first()->id)
            ->values();

        if ($candidates->isEmpty()) {
            return 0;
        }

        // Only tenants that have nothing flagged yet (keeps a re-run harmless).
        $alreadyFlagged = DB::table('bank_accounts')->where('show_on_documents', true)->pluck('tenant_id');

        return DB::table('bank_accounts')
            ->whereIn('id', $candidates)
            ->whereNotIn('tenant_id', $alreadyFlagged)
            ->update(['show_on_documents' => true]);
    }

    public function down(): void
    {
        Schema::table('bank_accounts', function (Blueprint $table) {
            $table->dropColumn(['show_on_documents', 'account_holder_name']);
        });
    }
};
