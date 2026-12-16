<?php

namespace App\Services\Messaging;

use App\Models\Customer;
use App\Models\Tenant;
use App\Services\SubscriptionLimitService;
use App\Support\Modules;

/**
 * G2-02: who gets payment reminders, when, and how.
 *
 * Schedule: offsets in days from the due date (−3 = three days before, 0 = on the day, 7 = a week
 * late). Each invoice gets at most one reminder per offset. A missed day catches up with the latest
 * offset reached only, never several at once.
 */
final class ReminderPolicy
{
    public const SETTING_ENABLED = 'reminders.payment_reminders';

    public const SETTING_SCHEDULE = 'reminders.schedule';

    public const SETTING_ATTACH_PDF = 'reminders.attach_pdf';

    /** G2-03: email the owner after the daily run when WhatsApp reminders are waiting. Default on. */
    public const SETTING_WHATSAPP_DIGEST = 'reminders.whatsapp_digest';

    /** G2-03: WhatsApp reminder tasks nobody sent are skipped after this many days. */
    public const TASK_LIFETIME_DAYS = 7;

    /** DG-12. Companies that had reminders on before G2-02 were migrated to [7, 14, 30]. */
    public const DEFAULT_SCHEDULE = [-3, 0, 7, 14, 30];

    public const MIN_OFFSET = -30;

    public const MAX_OFFSET = 365;

    public const MAX_STEPS = 8;

    public const CHANNELS = ['email', 'whatsapp', 'both', 'none'];

    public static function enabled(?Tenant $tenant): bool
    {
        return (bool) data_get($tenant?->settings, self::SETTING_ENABLED, false);
    }

    /** @return list<int> sorted, unique */
    public static function schedule(?Tenant $tenant): array
    {
        $schedule = self::normalise((array) data_get($tenant?->settings, self::SETTING_SCHEDULE, []));

        return $schedule ?: self::DEFAULT_SCHEDULE;
    }

    public static function attachPdf(?Tenant $tenant): bool
    {
        return (bool) data_get($tenant?->settings, self::SETTING_ATTACH_PDF, false);
    }

    public static function whatsappDigest(?Tenant $tenant): bool
    {
        return (bool) data_get($tenant?->settings, self::SETTING_WHATSAPP_DIGEST, true);
    }

    /** G2-03 / DG-11: the WhatsApp reminder queue is for paid plans. Without it, reminders go by email only. */
    public static function whatsappQueueAvailable(Tenant $tenant): bool
    {
        return Modules::enabled('whatsapp_reminders')
            && app(SubscriptionLimitService::class)->onPaidPlan($tenant);
    }

    /** @return list<int> */
    public static function normalise(array $offsets): array
    {
        $offsets = array_values(array_unique(array_map('intval', array_filter($offsets, 'is_numeric'))));
        $offsets = array_values(array_filter($offsets, fn (int $o) => $o >= self::MIN_OFFSET && $o <= self::MAX_OFFSET));
        sort($offsets);

        return $offsets;
    }

    /** The latest offset reached on this day, or null when the first one isn't reached yet. */
    public static function milestoneFor(array $schedule, int $daysFromDue): ?int
    {
        $reached = array_filter($schedule, fn (int $o) => $daysFromDue >= $o);

        return $reached ? max($reached) : null;
    }

    public static function templateKey(int $offset): string
    {
        return match (true) {
            $offset < 0 => 'reminder_before_due',
            $offset === 0 => 'reminder_due',
            default => 'reminder_overdue',
        };
    }

    /**
     * email, whatsapp, both or none. A customer with no choice saved gets email if they have an
     * address, else WhatsApp if they have a number, else nothing.
     */
    public static function channelFor(Customer $customer): string
    {
        if (in_array($customer->reminder_channel, self::CHANNELS, true)) {
            return $customer->reminder_channel;
        }

        return match (true) {
            filled($customer->email) => 'email',
            WhatsAppLink::numberFor($customer) !== null => 'whatsapp',
            default => 'none',
        };
    }
}
