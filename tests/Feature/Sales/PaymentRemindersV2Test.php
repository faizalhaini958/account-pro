<?php

namespace Tests\Feature\Sales;

use App\Mail\InvoiceMail;
use App\Models\Customer;
use App\Models\DocumentDelivery;
use App\Models\DocumentShare;
use App\Models\Invoice;
use App\Models\MessageTemplate;
use App\Models\ReminderTask;
use App\Models\Tenant;
use App\Services\Messaging\ReminderPolicy;
use App\Services\TenantContext;
use App\Support\Modules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/** G2-02 (replaces the P3-08 reminder tests in ScheduledCommandsTest). */
class PaymentRemindersV2Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Modules::save(['whatsapp_reminders' => true]);
        $this->travelTo(now()->setTime(10, 0));
    }

    public function test_only_open_invoices_of_companies_that_switched_reminders_on(): void
    {
        Mail::fake();
        $tenant = $this->tenant();
        $posted = $this->invoice($tenant, 'posted', 8);
        $partial = $this->invoice($tenant, 'partial', 15, ['outstanding_amount' => 40]);
        $notYet = $this->invoice($tenant, 'posted', -10);
        $skipped = [
            $this->invoice($tenant, 'paid', 20, ['outstanding_amount' => 0]),
            $this->invoice($tenant, 'draft', 20),
            $this->invoice($tenant, 'void', 20),
            $this->invoice($tenant, 'posted', 20, ['outstanding_amount' => 0]),
            $this->invoice($this->tenant(['enabled' => false]), 'posted', 20),
            $notYet,
        ];

        $this->artisan('invoices:payment-reminders')->assertSuccessful();

        Mail::assertQueued(InvoiceMail::class, 2);
        Mail::assertQueued(InvoiceMail::class, fn (InvoiceMail $m) => $m->invoice->is($posted));
        Mail::assertQueued(InvoiceMail::class, fn (InvoiceMail $m) => $m->invoice->is($partial));
        foreach ($skipped as $invoice) {
            Mail::assertNotQueued(InvoiceMail::class, fn (InvoiceMail $m) => $m->invoice->is($invoice));
        }

        $this->assertSame(7, $posted->fresh()->reminder_offset);
        $this->assertSame(14, $partial->fresh()->reminder_offset);
        $this->assertNotNull($posted->fresh()->last_reminder_sent_at);
        $this->assertNull($notYet->fresh()->reminder_offset);
    }

    public function test_each_step_of_the_schedule_sends_once(): void
    {
        Mail::fake();
        $tenant = $this->tenant();
        $invoice = $this->invoice($tenant, 'posted', -5);

        $sentOn = [];
        for ($day = -5; $day <= 31; $day++) {
            $before = count(Mail::queued(InvoiceMail::class));
            $this->artisan('invoices:payment-reminders')->assertSuccessful();
            if (count(Mail::queued(InvoiceMail::class)) > $before) {
                $sentOn[] = $day;
            }
            $this->travel(1)->days();
        }

        $this->assertSame([-3, 0, 7, 14, 30], $sentOn);
        $this->assertSame(30, $invoice->fresh()->reminder_offset);

        $templates = TenantContext::run($tenant, fn () => DocumentDelivery::orderBy('id')->get()->pluck('meta.template')->all());
        $this->assertSame(['reminder_before_due', 'reminder_due', 'reminder_overdue', 'reminder_overdue', 'reminder_overdue'], $templates);
    }

    public function test_missed_days_catch_up_with_one_reminder(): void
    {
        Mail::fake();
        $invoice = $this->invoice($this->tenant(), 'posted', 40);

        $this->artisan('invoices:payment-reminders')->assertSuccessful();
        $this->artisan('invoices:payment-reminders')->assertSuccessful();

        Mail::assertQueued(InvoiceMail::class, 1);
        $this->assertSame(30, $invoice->fresh()->reminder_offset);
    }

    public function test_the_company_schedule_is_used(): void
    {
        Mail::fake();
        $tenant = $this->tenant(['schedule' => [7, 14, 30]]);
        $dueToday = $this->invoice($tenant, 'posted', 0);
        $late = $this->invoice($tenant, 'posted', 7);

        $this->artisan('invoices:payment-reminders')->assertSuccessful();

        Mail::assertQueued(InvoiceMail::class, 1);
        Mail::assertQueued(InvoiceMail::class, fn (InvoiceMail $m) => $m->invoice->is($late));
        $this->assertNull($dueToday->fresh()->reminder_offset);
    }

    public function test_a_real_reminder_email_has_the_wording_link_and_log(): void
    {
        $tenant = $this->tenant();
        $invoice = $this->invoice($tenant, 'posted', 8, ['outstanding_amount' => 75.5]);

        $this->artisan('invoices:payment-reminders')->assertSuccessful();

        /** @var Email $email */
        $email = Mail::mailer()->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
        $this->assertSame("Peringatan bayaran: invois {$invoice->number} tertunggak 8 hari", $email->getSubject());
        $this->assertStringContainsString('RM 75.50', $email->getHtmlBody());
        $this->assertStringContainsString('/d/', $email->getHtmlBody());
        $this->assertCount(0, $email->getAttachments());

        $delivery = TenantContext::run($tenant, fn () => DocumentDelivery::sole());
        $this->assertSame('email', $delivery->channel);
        $this->assertSame('reminder', $delivery->purpose);
        $this->assertSame('sent', $delivery->status);
        $this->assertNull($delivery->sent_by);
        $this->assertSame(7, $delivery->meta['offset']);
        $this->assertNotNull($delivery->share_id);
        $this->assertSame(1, DocumentShare::withoutGlobalScope('tenant')->count());
    }

    public function test_the_pdf_is_attached_when_the_company_asks(): void
    {
        $this->invoice($this->tenant(['attach_pdf' => true]), 'posted', 8);

        $this->artisan('invoices:payment-reminders')->assertSuccessful();

        $email = Mail::mailer()->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
        $this->assertCount(1, $email->getAttachments());
    }

    public function test_customer_language_then_company_language(): void
    {
        Mail::fake();
        $tenant = $this->tenant();
        $english = $this->invoice($tenant, 'posted', 0, [], ['preferred_locale' => 'en']);
        $malay = $this->invoice($tenant, 'posted', 0);

        $enTenant = $this->tenant(['document_locale' => 'en']);
        $companyEnglish = $this->invoice($enTenant, 'posted', 0);
        $customerMalay = $this->invoice($enTenant, 'posted', 0, [], ['preferred_locale' => 'ms']);

        $this->artisan('invoices:payment-reminders')->assertSuccessful();

        $subjects = [];
        foreach (Mail::queued(InvoiceMail::class) as $mail) {
            $subjects[$mail->invoice->id] = [$mail->locale, $mail->subjectLine];
        }

        $this->assertSame(['en', "Invoice {$english->number} is due today"], $subjects[$english->id]);
        $this->assertSame(['ms', "Invois {$malay->number} perlu dibayar hari ini"], $subjects[$malay->id]);
        $this->assertSame('en', $subjects[$companyEnglish->id][0]);
        $this->assertSame('ms', $subjects[$customerMalay->id][0]);
    }

    public function test_the_company_wording_is_used(): void
    {
        Mail::fake();
        $tenant = $this->tenant();
        $invoice = $this->invoice($tenant, 'posted', 8, ['outstanding_amount' => 12]);
        MessageTemplate::create([
            'tenant_id' => $tenant->id, 'key' => 'reminder_overdue', 'channel' => 'email', 'locale' => 'ms',
            'subject' => 'Tuntutan {invoice_number}', 'body' => 'Hai {customer_name}, baki {amount_due}, lewat {days_overdue} hari.',
        ]);

        $this->artisan('invoices:payment-reminders')->assertSuccessful();

        Mail::assertQueued(InvoiceMail::class, fn (InvoiceMail $m) => $m->subjectLine === "Tuntutan {$invoice->number}"
            && $m->body === 'Hai Ali Trading, baki RM 12.00, lewat 8 hari.');
    }

    public function test_channels(): void
    {
        Mail::fake();
        $tenant = $this->tenant();
        $none = $this->invoice($tenant, 'posted', 8, [], ['reminder_channel' => 'none']);
        $emailNoAddress = $this->invoice($tenant, 'posted', 8, [], ['reminder_channel' => 'email', 'email' => null]);
        $whatsapp = $this->invoice($tenant, 'posted', 8, [], ['reminder_channel' => 'whatsapp', 'mobile' => '0123456789']);
        $both = $this->invoice($tenant, 'posted', 8, [], ['reminder_channel' => 'both', 'mobile' => '0123456789']);
        $autoWhatsapp = $this->invoice($tenant, 'posted', 8, [], ['email' => null, 'mobile' => '0123456789']);
        $autoNothing = $this->invoice($tenant, 'posted', 8, [], ['email' => null]);

        $this->artisan('invoices:payment-reminders')->assertSuccessful();

        Mail::assertQueued(InvoiceMail::class, 1);
        Mail::assertQueued(InvoiceMail::class, fn (InvoiceMail $m) => $m->invoice->is($both));

        $tasks = ReminderTask::withoutGlobalScope('tenant')->orderBy('invoice_id')->get();
        $this->assertEqualsCanonicalizing([$whatsapp->id, $both->id, $autoWhatsapp->id], $tasks->pluck('invoice_id')->all());
        $this->assertTrue($tasks->every(fn (ReminderTask $t) => $t->status === 'open' && $t->offset === 7 && $t->due_on->isToday()));

        // Nothing sent: the offset isn't marked, so a later change of channel or address still applies.
        foreach ([$none, $emailNoAddress, $autoNothing] as $invoice) {
            $this->assertNull($invoice->fresh()->reminder_offset);
        }
        $this->assertSame(7, $whatsapp->fresh()->reminder_offset);
    }

    public function test_a_newer_whatsapp_reminder_replaces_an_unsent_one(): void
    {
        $tenant = $this->tenant();
        $invoice = $this->invoice($tenant, 'posted', 8, [], ['reminder_channel' => 'whatsapp', 'mobile' => '0123456789']);

        $this->artisan('invoices:payment-reminders')->assertSuccessful();
        $this->travel(7)->days();
        $this->artisan('invoices:payment-reminders')->assertSuccessful();

        $tasks = ReminderTask::withoutGlobalScope('tenant')->where('invoice_id', $invoice->id)->orderBy('offset')->get();
        $this->assertSame([7, 14], $tasks->pluck('offset')->all());
        $this->assertSame(['skipped', 'open'], $tasks->pluck('status')->all());
        $this->assertSame('superseded', $tasks[0]->skip_reason);
    }

    public function test_no_reminder_on_the_day_the_invoice_was_sent(): void
    {
        Mail::fake();
        $tenant = $this->tenant();
        $invoice = $this->invoice($tenant, 'posted', 8);
        TenantContext::run($tenant, fn () => DocumentDelivery::create([
            'tenant_id' => $tenant->id, 'deliverable_type' => $invoice->getMorphClass(), 'deliverable_id' => $invoice->id,
            'channel' => 'whatsapp', 'purpose' => 'invoice', 'status' => 'opened_wa', 'sent_at' => now(),
        ]));

        $this->artisan('invoices:payment-reminders')->assertSuccessful();
        Mail::assertNothingQueued();

        $this->travel(1)->days();
        $this->artisan('invoices:payment-reminders')->assertSuccessful();
        Mail::assertQueued(InvoiceMail::class, 1);
    }

    public function test_back_to_back_steps_are_not_blocked_by_the_previous_reminder(): void
    {
        Mail::fake();
        $invoice = $this->invoice($this->tenant(['schedule' => [0, 1]]), 'posted', 0);

        $this->artisan('invoices:payment-reminders')->assertSuccessful();
        $this->travel(1)->days();
        $this->artisan('invoices:payment-reminders')->assertSuccessful();

        Mail::assertQueued(InvoiceMail::class, 2);
        $this->assertSame(1, $invoice->fresh()->reminder_offset);
    }

    public function test_no_reminder_on_the_invoice_date(): void
    {
        Mail::fake();
        // Posted this morning, due in three days: the user hasn't had a chance to send it yet.
        $invoice = $this->invoice($this->tenant(), 'posted', -3, ['date' => now()->toDateString()]);

        $this->artisan('invoices:payment-reminders')->assertSuccessful();
        Mail::assertNothingQueued();

        $this->travel(1)->days();
        $this->artisan('invoices:payment-reminders')->assertSuccessful();
        Mail::assertQueued(InvoiceMail::class, 1);
        $this->assertSame(-3, $invoice->fresh()->reminder_offset);
    }

    public function test_dry_run_changes_nothing(): void
    {
        Mail::fake();
        $tenant = $this->tenant();
        $invoice = $this->invoice($tenant, 'posted', 8);
        $this->invoice($tenant, 'posted', 8, [], ['reminder_channel' => 'whatsapp', 'mobile' => '0123456789']);

        $this->artisan('invoices:payment-reminders', ['--dry-run' => true])
            ->expectsOutputToContain('Would queue 1 email(s) and 1 WhatsApp task(s)')
            ->assertSuccessful();

        Mail::assertNothingQueued();
        $this->assertSame(0, DocumentDelivery::withoutGlobalScope('tenant')->count());
        $this->assertSame(0, ReminderTask::withoutGlobalScope('tenant')->count());
        $this->assertSame(0, DocumentShare::withoutGlobalScope('tenant')->count());
        $this->assertNull($invoice->fresh()->reminder_offset);
    }

    public function test_offsets_carried_over_from_reminder_level_are_respected(): void
    {
        Mail::fake();
        // Already reminded at 14 days under P3-08 (migrated: reminder_offset = reminder_level).
        $invoice = $this->invoice($this->tenant(), 'posted', 20, ['reminder_level' => 14, 'reminder_offset' => 14]);

        $this->artisan('invoices:payment-reminders')->assertSuccessful();

        Mail::assertNothingQueued();
        $this->assertSame(14, $invoice->fresh()->reminder_offset);
    }

    public function test_policy_helpers(): void
    {
        $this->assertSame([-3, 0, 7, 14, 30], ReminderPolicy::schedule(new Tenant));
        $this->assertSame([-3, 5, 30], ReminderPolicy::normalise(['30', -3, 5, 5, 'x', 999]));
        $this->assertNull(ReminderPolicy::milestoneFor([-3, 0, 7], -4));
        $this->assertSame(-3, ReminderPolicy::milestoneFor([-3, 0, 7], -1));
        $this->assertSame(7, ReminderPolicy::milestoneFor([-3, 0, 7], 100));
        $this->assertSame('reminder_before_due', ReminderPolicy::templateKey(-1));
        $this->assertSame('reminder_due', ReminderPolicy::templateKey(0));
        $this->assertSame('reminder_overdue', ReminderPolicy::templateKey(1));
    }

    private function tenant(array $reminders = []): Tenant
    {
        $reminders += ['enabled' => true];
        $settings = ['reminders' => array_filter([
            'payment_reminders' => $reminders['enabled'],
            'schedule' => $reminders['schedule'] ?? null,
            'attach_pdf' => $reminders['attach_pdf'] ?? null,
        ], fn ($v) => $v !== null)];
        if (isset($reminders['document_locale'])) {
            $settings['document_locale'] = $reminders['document_locale'];
        }

        $tenant = Tenant::factory()->create(['name' => 'Kedai Contoh Sdn Bhd']);
        $tenant->forceFill(['settings' => array_merge($tenant->settings ?? [], $settings)])->save();

        return $tenant;
    }

    /** @param  int  $daysOverdue  negative = due in the future */
    private function invoice(Tenant $tenant, string $status, int $daysOverdue, array $attributes = [], array $customer = []): Invoice
    {
        return TenantContext::run($tenant, function () use ($tenant, $status, $daysOverdue, $attributes, $customer) {
            $customer = Customer::factory()->create(array_merge([
                'tenant_id' => $tenant->id,
                'name' => 'Ali Trading',
                'email' => 'ali@pelanggan.my',
                'phone' => null,
                'mobile' => null,
            ], $customer));

            return Invoice::factory()->create(array_merge([
                'tenant_id' => $tenant->id,
                'customer_id' => $customer->id,
                'status' => $status,
                'date' => now()->subDays($daysOverdue + 30),
                'due_date' => now()->subDays($daysOverdue)->toDateString(),
                'total' => 100,
                'paid_amount' => 0,
                'outstanding_amount' => 100,
            ], $attributes));
        });
    }
}
