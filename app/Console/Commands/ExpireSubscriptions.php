<?php

namespace App\Console\Commands;

use App\Models\SubscriptionPlan;
use App\Models\UserSubscription;
use App\Services\SubscriptionLimitService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Marks subscriptions whose period has ended as `expired` (P3-08). SubscriptionObserver then sends
 * SubscriptionExpiredNotification.
 *
 * D11 (recommendation, confirm): when everything the user owns fits the Free plan, they move to a
 * new Free subscription and keep working within Free limits. Otherwise their companies become
 * read-only (EnsureSubscriptionActive) until they renew or reduce usage.
 */
class ExpireSubscriptions extends Command
{
    protected $signature = 'subscriptions:expire {--dry-run : List, change nothing}';

    protected $description = 'Expire ended subscriptions and downgrade to Free where usage fits';

    public function handle(SubscriptionLimitService $limits): int
    {
        $free = SubscriptionPlan::where('code', 'free')->where('is_active', true)->first();
        $expired = 0;
        $downgraded = 0;

        UserSubscription::query()
            ->where('status', 'active')
            ->whereNotNull('ends_at')
            ->where('ends_at', '<=', now())
            ->with(['user', 'plan'])
            ->orderBy('id')
            ->each(function (UserSubscription $subscription) use ($free, $limits, &$expired, &$downgraded) {
                $user = $subscription->user;
                $fits = $user && $free && $subscription->plan_id !== $free->id && $limits->fitsPlan($user, $free);

                $this->line(sprintf('  #%d %s (%s, ended %s)%s', $subscription->id, $user?->email ?? '?',
                    $subscription->plan?->code ?? '?', $subscription->ends_at->toDateString(), $fits ? ' → Free' : ''));
                $expired++;

                if ($this->option('dry-run')) {
                    $downgraded += $fits ? 1 : 0;

                    return;
                }

                DB::transaction(function () use ($subscription, $user, $free, $fits, &$downgraded) {
                    // Through the model so SubscriptionObserver sends the expiry notification.
                    $subscription->update(['status' => 'expired']);

                    $hasOtherActive = $user && $user->subscriptions()->active()->whereKeyNot($subscription->id)->exists();

                    if ($fits && ! $hasOtherActive) {
                        UserSubscription::create([
                            'user_id' => $user->id,
                            'plan_id' => $free->id,
                            'status' => 'active',
                            'billing_cycle' => 'monthly',
                            'price' => 0,
                            'starts_at' => now(),
                            'ends_at' => null,
                            'metadata' => ['type' => 'downgrade_on_expiry', 'from_subscription_id' => $subscription->id],
                        ]);
                        $downgraded++;
                    }
                });
            });

        $this->info(($this->option('dry-run') ? 'Would expire' : 'Expired')." {$expired} subscription(s); {$downgraded} moved to Free.");

        return self::SUCCESS;
    }
}
