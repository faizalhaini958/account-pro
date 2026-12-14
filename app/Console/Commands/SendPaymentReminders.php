<?php

namespace App\Console\Commands;

use App\Mail\PaymentReminderMail;
use App\Models\Invoice;
use App\Models\Tenant;
use App\Services\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

/**
 * Overdue-invoice reminders to customers (P3-08).
 *
 * - Only companies that switched reminders on (Settings → Accounting → payment reminders).
 * - Only posted / partly paid invoices with an outstanding balance past their due date.
 * - One email per milestone (7, 14, 30 days overdue). A missed day catches up with one email for
 *   the latest milestone reached, never several, and never the same milestone twice.
 */
class SendPaymentReminders extends Command
{
    protected $signature = 'invoices:payment-reminders {--tenant= : Only this company id} {--dry-run : List, send nothing}';

    protected $description = 'Send payment reminder emails for overdue invoices';

    /** Days overdue at which a reminder goes out. */
    public const MILESTONES = [7, 14, 30];

    public const SETTING = 'reminders.payment_reminders';

    public function handle(): int
    {
        $tenants = Tenant::query()
            ->where('is_active', true)
            ->when($this->option('tenant'), fn ($q, $id) => $q->whereKey($id))
            ->orderBy('id')
            ->get()
            ->filter(fn (Tenant $tenant) => (bool) data_get($tenant->settings, self::SETTING, false));

        $total = 0;

        foreach ($tenants as $tenant) {
            $sent = TenantContext::run($tenant, fn () => $this->remindTenant($tenant));
            $this->line("{$tenant->name} (#{$tenant->id}): {$sent} reminder(s)");
            $total += $sent;
        }

        $this->info(($this->option('dry-run') ? 'Would send' : 'Sent')." {$total} reminder(s) for {$tenants->count()} company(ies).");

        return self::SUCCESS;
    }

    private function remindTenant(Tenant $tenant): int
    {
        $sent = 0;
        $today = now()->startOfDay();

        // G3-03: invoices under an open Letter of Demand get no more reminders.
        $underDemand = \App\Services\Sales\DemandLetterService::invoiceIdsUnderOpenLetters();

        Invoice::query()
            ->whereIn('status', ['posted', 'partial'])
            ->when($underDemand, fn ($q) => $q->whereNotIn('id', $underDemand))
            ->where('outstanding_amount', '>', 0)
            ->whereNotNull('due_date')
            ->whereDate('due_date', '<=', $today->copy()->subDays(min(self::MILESTONES)))
            ->with('customer')
            ->orderBy('id')
            ->each(function (Invoice $invoice) use ($today, &$sent) {
                $daysOverdue = (int) $invoice->due_date->copy()->startOfDay()->diffInDays($today);
                $milestone = $this->milestoneFor($daysOverdue);

                if ($milestone === null || $milestone <= (int) $invoice->reminder_level) {
                    return;
                }

                $email = $invoice->customer?->email;
                if (! $email) {
                    return;
                }

                $this->line("  {$invoice->invoice_number} → {$email} ({$daysOverdue} days overdue)");

                if ($this->option('dry-run')) {
                    $sent++;

                    return;
                }

                Mail::to($email)->send(new PaymentReminderMail($invoice, $invoice->customer, $daysOverdue));

                // Quietly: a reminder is not an edit of the invoice (no audit entry, no updated_by).
                $invoice->forceFill(['reminder_level' => $milestone, 'last_reminder_sent_at' => now()])->saveQuietly();
                $sent++;
            });

        return $sent;
    }

    /** Latest milestone reached, or null when not overdue long enough. */
    private function milestoneFor(int $daysOverdue): ?int
    {
        $reached = array_filter(self::MILESTONES, fn (int $m) => $daysOverdue >= $m);

        return $reached ? max($reached) : null;
    }
}
