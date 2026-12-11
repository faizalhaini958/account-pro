<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * P3-09: one payment model. Checkout, callbacks, redirects and receipts all use `transactions`
 * (App\Models\Transaction); only the observer and admin revenue read `payment_transactions`, which
 * nothing writes. `transactions` gains the fields the other table had (subscription link, paid_at,
 * gateway response) and any rows in `payment_transactions` are copied across.
 *
 * `payment_transactions` is left in place, unused, and dropped in a later release.
 */
return new class extends Migration
{
    private const STATUS_MAP = [
        'completed' => 'success',
        'pending' => 'pending',
        'processing' => 'pending',
        'failed' => 'failed',
        'cancelled' => 'failed',
        'refunded' => 'refunded',
    ];

    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->foreignId('subscription_id')->nullable()->after('plan_id')
                ->constrained('user_subscriptions')->nullOnDelete();
            $table->json('gateway_response')->nullable()->after('metadata');
            $table->timestamp('paid_at')->nullable()->after('gateway_response');
            $table->index('transaction_id');
        });

        // Successful payments: the last update is when the payment was confirmed.
        DB::table('transactions')->where('status', 'success')->whereNull('paid_at')
            ->update(['paid_at' => DB::raw('updated_at')]);

        $this->copyLegacyRows();
    }

    /** Copies `payment_transactions` rows not copied yet. Idempotent. */
    public function copyLegacyRows(): void
    {
        if (! Schema::hasTable('payment_transactions')) {
            return;
        }

        DB::table('payment_transactions')->orderBy('id')->each(function ($row) {
            // The same payment may already be in `transactions` under either gateway reference
            // (the demo seeder wrote both tables), or copied by an earlier run.
            $references = array_values(array_filter([$row->gateway_transaction_id, $row->gateway_reference]));
            $alreadyCopied = DB::table('transactions')
                ->where(function ($q) use ($row, $references) {
                    $q->where('metadata', 'like', '%"migrated_from_payment_transactions":'.$row->id.'}%')
                        ->orWhere('metadata', 'like', '%"migrated_from_payment_transactions":'.$row->id.',%');
                    if ($references !== []) {
                        $q->orWhere(fn ($q) => $q->where('gateway', $row->gateway_code)->whereIn('transaction_id', $references));
                    }
                })
                ->exists();

            if ($alreadyCopied) {
                return;
            }

            $planId = $row->subscription_id
                ? DB::table('user_subscriptions')->where('id', $row->subscription_id)->value('plan_id')
                : null;

            if (! $planId) {
                Log::warning('P3-09: payment_transactions row not copied (no plan)', ['id' => $row->id]);

                return;
            }

            $metadata = json_decode((string) $row->metadata, true) ?: [];
            $metadata['migrated_from_payment_transactions'] = $row->id;
            if ($row->description) {
                $metadata['description'] = $row->description;
            }

            DB::table('transactions')->insert([
                'user_id' => $row->user_id,
                'plan_id' => $planId,
                'subscription_id' => $row->subscription_id,
                'gateway' => $row->gateway_code,
                'transaction_id' => $row->gateway_transaction_id ?? $row->gateway_reference,
                'amount' => $row->amount,
                'currency' => $row->currency,
                'status' => self::STATUS_MAP[$row->status] ?? $row->status,
                'metadata' => json_encode($metadata),
                'gateway_response' => $row->gateway_response,
                'paid_at' => $row->paid_at,
                'created_at' => $row->created_at,
                'updated_at' => $row->updated_at,
            ]);
        });
    }

    public function down(): void
    {
        DB::table('transactions')->whereNotNull('metadata')
            ->where('metadata', 'like', '%migrated_from_payment_transactions%')
            ->delete();

        Schema::table('transactions', function (Blueprint $table) {
            $table->dropIndex(['transaction_id']);
            $table->dropConstrainedForeignId('subscription_id');
            $table->dropColumn(['gateway_response', 'paid_at']);
        });
    }
};
