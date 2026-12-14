<?php

namespace App\Console\Commands;

use App\Mail\InvoiceMail;
use App\Models\DocumentDelivery;
use App\Models\Invoice;
use App\Models\ReminderTask;
use App\Models\Tenant;
use App\Services\Messaging\MessageTemplates;
use App\Services\Messaging\ReminderPolicy;
use App\Services\Sharing\DocumentShareService;
use App\Services\TenantContext;
use App\Support\DocumentLocale;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * Payment reminders to customers (P3-08, v2 in G2-02).
 *
 * - Only companies that switched reminders on (Settings → Reminders).
 * - Posted / partly paid invoices with a balance, on the company's schedule of offsets from the due
 *   date (ReminderPolicy). One reminder per offset; a missed day catches up with the latest only.
 * - Channel per customer: email is queued now with a fresh customer link; WhatsApp becomes a
 *   reminder task for a person to send (wa.me needs a click, G2-03); "none" is skipped.
 * - Wording from the company's message templates, in the customer's language.
 * - Not on the invoice's own date (it may not have been sent yet), and not within 24 hours of the
 *   user sending it (email, WhatsApp, link): the reminder waits for the next run.
 *
 * G3-03 will add: no reminders while a Letter of Demand covering the invoice is open.
 */
class SendPaymentReminders extends Command
{
    protected $signature = 'invoices:payment-reminders {--tenant= : Only this company id} {--dry-run : List, send nothing}';

    protected $description = 'Send payment reminders (email now, WhatsApp as tasks) on each company\'s schedule';

    public function __construct(private readonly DocumentShareService $shares)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $tenants = Tenant::query()
            ->where('is_active', true)
            ->when($this->option('tenant'), fn ($q, $id) => $q->whereKey($id))
            ->orderBy('id')
            ->get()
            ->filter(fn (Tenant $tenant) => ReminderPolicy::enabled($tenant));

        $totals = ['email' => 0, 'whatsapp' => 0];

        foreach ($tenants as $tenant) {
            $counts = TenantContext::run($tenant, fn () => $this->remindTenant($tenant));
            $this->line("{$tenant->name} (#{$tenant->id}): {$counts['email']} email(s), {$counts['whatsapp']} WhatsApp task(s)");
            $totals['email'] += $counts['email'];
            $totals['whatsapp'] += $counts['whatsapp'];
        }

        $verb = $this->option('dry-run') ? 'Would queue' : 'Queued';
        $this->info("{$verb} {$totals['email']} email(s) and {$totals['whatsapp']} WhatsApp task(s) for {$tenants->count()} company(ies).");

        return self::SUCCESS;
    }

    /** @return array{email: int, whatsapp: int} */
    private function remindTenant(Tenant $tenant): array
    {
        $counts = ['email' => 0, 'whatsapp' => 0];
        $today = now()->startOfDay();
        $schedule = ReminderPolicy::schedule($tenant);
        $attachPdf = ReminderPolicy::attachPdf($tenant);

        Invoice::query()
            ->whereIn('status', ['posted', 'partial'])
            ->where('outstanding_amount', '>', 0)
            ->whereNotNull('due_date')
            // Due date ≤ today − first offset (for −3: due within the next three days, or earlier).
            ->whereDate('due_date', '<=', $today->copy()->subDays(min($schedule)))
            ->with(['customer', 'tenant'])
            ->orderBy('id')
            ->each(function (Invoice $invoice) use ($today, $schedule, $attachPdf, &$counts) {
                $daysFromDue = (int) $invoice->due_date->copy()->startOfDay()->diffInDays($today, false);
                $offset = ReminderPolicy::milestoneFor($schedule, $daysFromDue);

                if ($offset === null || ($invoice->reminder_offset !== null && $offset <= (int) $invoice->reminder_offset)) {
                    return;
                }

                $customer = $invoice->customer;
                if (! $customer) {
                    return;
                }

                $channel = ReminderPolicy::channelFor($customer);
                $email = in_array($channel, ['email', 'both'], true) && filled($customer->email) ? $customer->email : null;
                $whatsapp = in_array($channel, ['whatsapp', 'both'], true);

                if (! $email && ! $whatsapp) {
                    // "none", or email chosen but no address. The offset isn't marked, so a later change applies.
                    return;
                }

                if ($invoice->date && $invoice->date->copy()->startOfDay()->gte($today)) {
                    return;
                }

                if ($this->sentByUserSince($invoice, now()->subDay())) {
                    $this->line("  {$invoice->number}: sent to the customer in the last 24 hours, waiting until the next run");

                    return;
                }

                $label = $offset < 0 ? abs($offset).' day(s) before due' : ($offset === 0 ? 'due today' : "{$daysFromDue} day(s) overdue");
                $this->line("  {$invoice->number} → ".implode(' + ', array_filter([$email, $whatsapp ? 'WhatsApp task' : null]))." ({$label})");

                if ($this->option('dry-run')) {
                    $counts['email'] += $email ? 1 : 0;
                    $counts['whatsapp'] += $whatsapp ? 1 : 0;

                    return;
                }

                DB::transaction(function () use ($invoice, $offset, $email, $whatsapp, $attachPdf, $today, &$counts) {
                    if ($email) {
                        $this->queueEmail($invoice, $email, $offset, $attachPdf, $today);
                        $counts['email']++;
                    }
                    if ($whatsapp) {
                        $this->createTask($invoice, $offset, $today);
                        $counts['whatsapp']++;
                    }

                    // Quietly: a reminder is not an edit of the invoice (no audit entry, no updated_by).
                    $invoice->forceFill(['reminder_offset' => $offset, 'last_reminder_sent_at' => now()])->saveQuietly();
                });
            });

        return $counts;
    }

    private function queueEmail(Invoice $invoice, string $to, int $offset, bool $attachPdf, CarbonInterface $today): void
    {
        $locale = DocumentLocale::for($invoice->customer, $invoice->tenant);
        $key = ReminderPolicy::templateKey($offset);
        ['share' => $share, 'url' => $url] = $this->shares->create($invoice);

        $message = MessageTemplates::renderFor($key, 'email', $locale, MessageTemplates::valuesFor($invoice, $locale, $url, $today));

        $delivery = DocumentDelivery::create([
            'tenant_id' => $invoice->tenant_id,
            'deliverable_type' => $invoice->getMorphClass(),
            'deliverable_id' => $invoice->id,
            'channel' => DocumentDelivery::CHANNEL_EMAIL,
            'purpose' => DocumentDelivery::PURPOSE_REMINDER,
            'recipient' => $to,
            'share_id' => $share->id,
            'sent_by' => null,
            'status' => DocumentDelivery::STATUS_QUEUED,
            'meta' => ['offset' => $offset, 'template' => $key, 'locale' => $locale, 'subject' => $message['subject'], 'attach_pdf' => $attachPdf],
        ]);

        Mail::to($to)->locale($locale)->queue(new InvoiceMail(
            $invoice,
            $message['subject'],
            $message['body'],
            $url,
            $attachPdf,
            $delivery->id,
        ));
    }

    /** One open task per invoice: a newer offset replaces an older task nobody sent. */
    private function createTask(Invoice $invoice, int $offset, CarbonInterface $today): void
    {
        ReminderTask::where('invoice_id', $invoice->id)
            ->where('status', ReminderTask::STATUS_OPEN)
            ->update(['status' => ReminderTask::STATUS_SKIPPED, 'skip_reason' => 'superseded', 'actioned_at' => now()]);

        ReminderTask::firstOrCreate(
            ['invoice_id' => $invoice->id, 'offset' => $offset],
            [
                'tenant_id' => $invoice->tenant_id,
                'customer_id' => $invoice->customer_id,
                'due_on' => $today->toDateString(),
                'status' => ReminderTask::STATUS_OPEN,
            ],
        );
    }

    /** Sends by a person (not earlier reminders, which the schedule already spaces out). */
    private function sentByUserSince(Invoice $invoice, CarbonInterface $since): bool
    {
        return DocumentDelivery::where('deliverable_type', $invoice->getMorphClass())
            ->where('deliverable_id', $invoice->id)
            ->where('purpose', '!=', DocumentDelivery::PURPOSE_REMINDER)
            ->where('created_at', '>', $since)
            ->exists();
    }
}
