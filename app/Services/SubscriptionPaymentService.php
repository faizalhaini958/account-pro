<?php

namespace App\Services;

use App\Models\Transaction;
use App\Models\UserSubscription;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class SubscriptionPaymentService
{
    public function process(Transaction $payment, string $status, string $amount, string $currency, array $metadata = []): bool
    {
        return DB::transaction(function () use ($payment, $status, $amount, $currency, $metadata): bool {
            $payment = Transaction::whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if ($payment->status === 'success') {
                return false;
            }

            if ($payment->currency !== $currency || (int) round((float) $payment->amount * 100) !== (int) round((float) $amount * 100)) {
                throw new RuntimeException('Verified payment amount or currency does not match the order.');
            }

            if (! in_array($status, ['pending', 'failed', 'success'], true)) {
                throw new RuntimeException('Invalid payment status.');
            }

            if ($status === 'success') {
                $subscription = UserSubscription::where('user_id', $payment->user_id)
                    ->latest('id')->lockForUpdate()->first();
                if (! $subscription) {
                    throw new RuntimeException('Subscription not found for payment.');
                }

                $cycle = $payment->metadata['billing_cycle'] ?? $subscription->billing_cycle;
                if (! in_array($cycle, ['monthly', 'yearly'], true)) {
                    throw new RuntimeException('Invalid billing cycle.');
                }

                $samePlan = (int) $subscription->plan_id === (int) $payment->plan_id;
                $startsAt = $samePlan && $subscription->ends_at?->isFuture()
                    ? $subscription->ends_at->copy()
                    : now();
                $endsAt = $cycle === 'yearly' ? $startsAt->copy()->addYear() : $startsAt->copy()->addMonth();

                $subscription->update([
                    'plan_id' => $payment->plan_id,
                    'status' => 'active',
                    'billing_cycle' => $cycle,
                    'price' => $payment->amount,
                    'starts_at' => $samePlan ? $subscription->starts_at : now(),
                    'ends_at' => $endsAt,
                    'trial_ends_at' => null,
                    'cancelled_at' => null,
                    'payment_gateway' => $payment->gateway,
                    'gateway_subscription_id' => $payment->transaction_id,
                ]);

                $payment->forceFill(['subscription_id' => $subscription->id, 'paid_at' => now()]);
            }

            $payment->update([
                'status' => $status,
                'metadata' => array_merge($payment->metadata ?? [], $metadata),
            ]);

            return $status === 'success';
        });
    }
}
