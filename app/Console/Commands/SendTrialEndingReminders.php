<?php

namespace App\Console\Commands;

use App\Models\UserSubscription;
use App\Notifications\TrialEndingNotification;
use Illuminate\Console\Command;

/**
 * Trial-ending reminders (P3-08). Registration creates trials as status `active` with
 * `trial_ends_at` set (paying clears it), so trials are found by date, not by a `trialing` status.
 * One email per milestone (7, 3, 1 days left); a missed day catches up once.
 */
class SendTrialEndingReminders extends Command
{
    protected $signature = 'subscriptions:trial-reminders {--dry-run : List, send nothing}';

    protected $description = 'Send trial ending reminder emails';

    public const MILESTONES = [7, 3, 1];

    public function handle(): int
    {
        $sent = 0;

        UserSubscription::query()
            ->where('status', 'active')
            ->whereNotNull('trial_ends_at')
            ->where('trial_ends_at', '>', now())
            ->where('trial_ends_at', '<=', now()->addDays(max(self::MILESTONES)))
            ->with(['user', 'plan'])
            ->orderBy('id')
            ->each(function (UserSubscription $subscription) use (&$sent) {
                $daysLeft = max(1, (int) ceil(now()->diffInMinutes($subscription->trial_ends_at) / 1440));
                $milestone = min(array_filter(self::MILESTONES, fn (int $m) => $daysLeft <= $m));
                $alreadySent = $subscription->trial_reminder_days_sent;

                if (! $subscription->user || ($alreadySent !== null && $alreadySent <= $milestone)) {
                    return;
                }

                $this->line("  {$subscription->user->email}: {$daysLeft} day(s) left");
                $sent++;

                if ($this->option('dry-run')) {
                    return;
                }

                $subscription->user->notify(new TrialEndingNotification($subscription, $subscription->plan, $daysLeft));
                $subscription->forceFill(['trial_reminder_days_sent' => $milestone])->saveQuietly();
            });

        $this->info(($this->option('dry-run') ? 'Would send' : 'Sent')." {$sent} trial reminder(s).");

        return self::SUCCESS;
    }
}
