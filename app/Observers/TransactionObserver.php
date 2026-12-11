<?php

namespace App\Observers;

use App\Models\Transaction;
use App\Models\UserSubscription;
use App\Notifications\PaymentFailedNotification;
use App\Notifications\PaymentSuccessfulNotification;
use Illuminate\Support\Facades\DB;

/**
 * Payment emails (P3-09). Replaces PaymentTransactionObserver, which watched a model that nothing
 * wrote, so no payment email was ever sent. Notifications go out after the surrounding database
 * transaction commits, so a rolled-back payment never emails.
 */
class TransactionObserver
{
    public function created(Transaction $transaction): void
    {
        $this->notifyOnStatus($transaction, null);
    }

    public function updated(Transaction $transaction): void
    {
        if ($transaction->wasChanged('status')) {
            $this->notifyOnStatus($transaction, $transaction->getOriginal('status'));
        }
    }

    private function notifyOnStatus(Transaction $transaction, ?string $oldStatus): void
    {
        $status = $transaction->status;

        if ($status === $oldStatus || ! in_array($status, ['success', 'failed'], true)) {
            return;
        }

        DB::afterCommit(function () use ($transaction, $status) {
            $user = $transaction->user;
            $subscription = $transaction->subscription_id
                ? UserSubscription::with('plan')->find($transaction->subscription_id)
                : UserSubscription::with('plan')->where('user_id', $transaction->user_id)->latest('id')->first();

            if (! $user || ! $subscription) {
                return;
            }

            if ($status === 'success') {
                $user->notify(new PaymentSuccessfulNotification($subscription, $subscription->plan, $transaction));

                return;
            }

            $response = $transaction->gateway_response ?? [];
            $user->notify(new PaymentFailedNotification(
                $subscription,
                (float) $transaction->amount,
                $response['error'] ?? $response['message'] ?? $transaction->metadata['reason'] ?? null,
            ));
        });
    }
}
