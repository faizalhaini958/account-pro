<?php

namespace Tests\Feature\Sales;

use App\Mail\InvoiceMail;
use App\Models\Customer;
use App\Models\DocumentDelivery;
use App\Models\DocumentShare;
use App\Models\Invoice;
use App\Models\ReminderTask;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserSubscription;
use App\Notifications\WhatsAppRemindersWaitingNotification;
use App\Services\Sharing\DocumentShareService;
use App\Services\SubscriptionLimitService;
use App\Services\TenantContext;
use App\Support\Modules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenantMembers;
use Tests\TestCase;

/** G2-03: the WhatsApp reminder queue, its expiry, the owner email and plan gating (DG-11). */
class ReminderTasksTest extends TestCase
{
    use CreatesTenantMembers;
    use RefreshDatabase;

    private Tenant $tenant;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Modules::save(['whatsapp_reminders' => true]);
        $this->seedRoles();
        $this->seed(\Database\Seeders\SubscriptionPlanSeeder::class);
        $this->travelTo(now()->setTime(10, 0));

        [$this->tenant, $this->owner] = $this->company('basic');
        TenantContext::setTenant($this->tenant);
        $this->actingAs($this->owner);
    }

    // ---- daily run ------------------------------------------------------------------------------

    public function test_disabled_module_hides_queue_and_keeps_email_reminders(): void
    {
        Mail::fake();
        Notification::fake();
        Modules::save(['whatsapp_reminders' => false]);

        $invoice = $this->invoice($this->tenant, 8, ['reminder_channel' => 'both']);
        $this->artisan('invoices:payment-reminders')->assertSuccessful();

        Mail::assertQueued(InvoiceMail::class, fn (InvoiceMail $mail) => $mail->invoice->is($invoice));
        $this->assertSame(0, ReminderTask::count());
        Notification::assertNothingSent();
        $this->get(route('sales.reminders.index'))->assertRedirect(route('dashboard'));
        $task = $this->task($invoice);
        $this->postJson(route('sales.reminders.send', $task))->assertForbidden();
        $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->where('whatsappReminders', null));
    }

    public function test_paid_plans_get_tasks_free_plans_get_email_only(): void
    {
        Mail::fake();
        Notification::fake();
        [$free] = $this->company('free');

        $paidBoth = $this->invoice($this->tenant, 8, ['reminder_channel' => 'both']);
        $freeBoth = $this->invoice($free, 8, ['reminder_channel' => 'both']);
        $freeWhatsapp = $this->invoice($free, 8, ['reminder_channel' => 'whatsapp']);

        $this->artisan('invoices:payment-reminders')->assertSuccessful();

        $tasks = ReminderTask::withoutGlobalScope('tenant')->pluck('invoice_id')->all();
        $this->assertSame([$paidBoth->id], $tasks);
        Mail::assertQueued(InvoiceMail::class, 2);
        Mail::assertQueued(InvoiceMail::class, fn (InvoiceMail $m) => $m->invoice->is($freeBoth));
        $this->assertNull($freeWhatsapp->fresh()->reminder_offset);
    }

    public function test_companies_without_subscription_history_keep_the_queue(): void
    {
        $legacy = Tenant::factory()->create();
        $this->assertTrue(app(SubscriptionLimitService::class)->onPaidPlan($legacy));

        [$free] = $this->company('free');
        $this->assertFalse(app(SubscriptionLimitService::class)->onPaidPlan($free));
        $this->assertTrue(app(SubscriptionLimitService::class)->onPaidPlan($this->tenant));
    }

    public function test_unsent_tasks_expire_and_settled_invoices_drop_out(): void
    {
        Notification::fake();
        $fresh = $this->task($this->invoice($this->tenant, 8), dueOn: now()->subDays(7));
        $old = $this->task($this->invoice($this->tenant, 20), dueOn: now()->subDays(8));
        $paid = $this->task($this->invoice($this->tenant, 8, [], ['status' => 'paid', 'outstanding_amount' => 0]));
        // A company that switched reminders off still gets its tasks tidied up.
        [$off] = $this->company('basic', enabled: false);
        $offOld = $this->task($this->invoice($off, 20), dueOn: now()->subDays(10));

        TenantContext::clear(); // as under the scheduler: no company in context
        $this->artisan('invoices:payment-reminders')->assertSuccessful();
        TenantContext::setTenant($this->tenant);

        $this->assertSame('open', $fresh->fresh()->status);
        $this->assertSame(['skipped', 'expired'], [$old->fresh()->status, $old->fresh()->skip_reason]);
        $this->assertSame(['skipped', 'settled'], [$paid->fresh()->status, $paid->fresh()->skip_reason]);
        $this->assertSame('expired', ReminderTask::withoutGlobalScope('tenant')->find($offOld->id)->skip_reason);
    }

    public function test_the_owner_is_emailed_when_whatsapp_reminders_are_waiting(): void
    {
        Notification::fake();
        Mail::fake();
        $this->invoice($this->tenant, 8, ['reminder_channel' => 'whatsapp']);
        $this->invoice($this->tenant, 15, ['reminder_channel' => 'whatsapp']);

        $this->artisan('invoices:payment-reminders')->assertSuccessful();

        Notification::assertSentTo($this->owner, WhatsAppRemindersWaitingNotification::class,
            fn ($n) => $n->count === 2 && $n->tenant->is($this->tenant));

        $mail = (new WhatsAppRemindersWaitingNotification($this->tenant, 2))->toMail($this->owner)->render();
        $this->assertStringContainsString('2 peringatan WhatsApp', (string) $mail);
        $this->assertStringContainsString(route('sales.reminders.index'), (string) $mail);
    }

    public function test_no_owner_email_when_switched_off_or_nothing_waiting(): void
    {
        Notification::fake();
        Mail::fake();
        $this->artisan('invoices:payment-reminders')->assertSuccessful();
        Notification::assertNothingSent();

        $settings = $this->tenant->settings;
        data_set($settings, 'reminders.whatsapp_digest', false);
        $this->tenant->update(['settings' => $settings]);
        $this->invoice($this->tenant, 8, ['reminder_channel' => 'whatsapp']);

        $this->artisan('invoices:payment-reminders')->assertSuccessful();
        Notification::assertNothingSent();
        $this->assertSame(1, ReminderTask::count());
    }

    // ---- the page -------------------------------------------------------------------------------

    public function test_page_lists_open_tasks_for_open_invoices(): void
    {
        $task = $this->task($this->invoice($this->tenant, 8, ['mobile' => '012-345 6789'], ['outstanding_amount' => 75]));
        $this->task($this->invoice($this->tenant, 8, [], ['status' => 'paid', 'outstanding_amount' => 0]));
        $this->task($this->invoice($this->tenant, 9), status: 'sent');

        $this->get(route('sales.reminders.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Sales/Reminders/Index')
                ->where('available', true)
                ->has('tasks', 1)
                ->where('tasks.0.id', $task->id)
                ->where('tasks.0.customer.number', '+60123456789')
                ->where('tasks.0.invoice.outstanding_amount', 75)
                ->where('tasks.0.days_overdue', 8));
    }

    public function test_free_plans_see_an_upgrade_note_and_cannot_send(): void
    {
        [$free, $freeOwner] = $this->company('free');
        $task = $this->task($this->invoice($free, 8));
        TenantContext::setTenant($free);
        $this->actingAs($freeOwner);

        $this->get(route('sales.reminders.index'))
            ->assertInertia(fn (Assert $page) => $page->where('available', false)->has('tasks', 0));
        $this->postJson(route('sales.reminders.send', $task))->assertForbidden();
        $this->postJson(route('sales.reminders.skip', $task))->assertForbidden();
        $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->where('whatsappReminders', null));
    }

    public function test_dashboard_shows_the_count(): void
    {
        $this->task($this->invoice($this->tenant, 8));
        $this->task($this->invoice($this->tenant, 9));

        $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->where('whatsappReminders', 2));
    }

    // ---- send / skip ----------------------------------------------------------------------------

    public function test_sending_opens_whatsapp_with_the_reminder_and_logs_it(): void
    {
        $invoice = $this->invoice($this->tenant, 8, ['mobile' => '012-345 6789'], ['outstanding_amount' => 75]);
        $task = $this->task($invoice);

        $url = $this->postJson(route('sales.reminders.send', $task))->assertOk()->json('url');

        $this->assertStringStartsWith('https://wa.me/60123456789?text=', $url);
        $text = rawurldecode(substr($url, strpos($url, '?text=') + 6));
        $this->assertStringContainsString("invois {$invoice->number}", $text);
        $this->assertStringContainsString('RM 75.00 telah tertunggak 8 hari', $text);
        preg_match('#/d/('.DocumentShareService::TOKEN_PATTERN.')#', $text, $m);
        $this->assertNotNull(app(DocumentShareService::class)->resolve($m[1]));

        $task->refresh();
        $this->assertSame('sent', $task->status);
        $this->assertSame($this->owner->id, $task->actioned_by);

        $delivery = DocumentDelivery::findOrFail($task->delivery_id);
        $this->assertSame(['whatsapp', 'reminder', 'opened_wa', '+60123456789'], [$delivery->channel, $delivery->purpose, $delivery->status, $delivery->recipient]);
        $this->assertSame($this->owner->id, $delivery->sent_by);
        $this->assertSame($task->id, $delivery->meta['task_id']);

        // Twice: refused, nothing new.
        $this->postJson(route('sales.reminders.send', $task))->assertStatus(409);
        $this->assertSame(1, DocumentDelivery::count());
        $this->assertSame(1, DocumentShare::count());
    }

    public function test_english_customer_and_no_number(): void
    {
        $task = $this->task($this->invoice($this->tenant, -3, ['preferred_locale' => 'en']), offset: -3);

        $url = $this->postJson(route('sales.reminders.send', $task))->assertOk()->json('url');

        $this->assertStringStartsWith('https://wa.me/?text=', $url);
        $this->assertStringContainsString('a friendly reminder', rawurldecode($url));
    }

    public function test_a_settled_invoice_is_skipped_instead_of_sent(): void
    {
        $invoice = $this->invoice($this->tenant, 8);
        $task = $this->task($invoice);
        $invoice->forceFill(['status' => 'paid', 'outstanding_amount' => 0])->saveQuietly();

        $this->postJson(route('sales.reminders.send', $task))->assertStatus(409);

        $this->assertSame(['skipped', 'settled'], [$task->fresh()->status, $task->fresh()->skip_reason]);
        $this->assertSame(0, DocumentDelivery::count());
    }

    public function test_skipping_with_a_reason(): void
    {
        $task = $this->task($this->invoice($this->tenant, 8));

        $this->postJson(route('sales.reminders.skip', $task), ['reason' => 'Called them'])->assertOk();
        $this->assertSame(['skipped', 'Called them'], [$task->fresh()->status, $task->fresh()->skip_reason]);
        $this->assertSame($this->owner->id, $task->fresh()->actioned_by);

        $this->postJson(route('sales.reminders.skip', $task))->assertStatus(409);
        $this->postJson(route('sales.reminders.send', $task))->assertStatus(409);
    }

    public function test_viewers_cannot_send_and_other_companies_get_404(): void
    {
        $task = $this->task($this->invoice($this->tenant, 8));

        $this->actingAs($this->memberWithRole($this->tenant, 'viewer'));
        $this->get(route('sales.reminders.index'))->assertOk();
        $this->postJson(route('sales.reminders.send', $task))->assertForbidden();

        [$other, $otherOwner] = $this->company('basic');
        TenantContext::setTenant($other);
        $this->actingAs($otherOwner);
        $this->postJson(route('sales.reminders.send', $task))->assertNotFound();
        $this->postJson(route('sales.reminders.skip', $task))->assertNotFound();
        $this->assertSame('open', $task->fresh()->status);
    }

    public function test_reminder_settings_show_plan_and_save_the_owner_email_switch(): void
    {
        $this->get(route('master.settings.reminders'))
            ->assertInertia(fn (Assert $page) => $page->where('whatsappAvailable', true)->where('settings.whatsapp_digest', true));

        $this->put(route('master.settings.reminders.update'), [
            'enabled' => true, 'schedule' => [7], 'attach_pdf' => false, 'whatsapp_digest' => false, 'document_locale' => 'ms',
        ])->assertSessionHasNoErrors();

        $this->assertFalse($this->tenant->fresh()->settings['reminders']['whatsapp_digest']);
    }

    /** @return array{0: Tenant, 1: User} a company whose owner is on the given plan */
    private function company(string $plan, bool $enabled = true): array
    {
        $tenant = Tenant::factory()->create(['name' => 'Kedai '.ucfirst($plan)]);
        $tenant->forceFill(['settings' => ['reminders' => ['payment_reminders' => $enabled]]])->save();
        $owner = $this->memberWithRole($tenant, 'owner');

        UserSubscription::create([
            'user_id' => $owner->id,
            'plan_id' => SubscriptionPlan::where('code', $plan)->value('id'),
            'status' => 'active',
            'billing_cycle' => 'monthly',
            'starts_at' => now()->subMonth(),
            'ends_at' => now()->addMonth(),
        ]);

        return [$tenant, $owner];
    }

    private function invoice(Tenant $tenant, int $daysOverdue, array $customer = [], array $attributes = []): Invoice
    {
        return TenantContext::run($tenant, function () use ($tenant, $daysOverdue, $customer, $attributes) {
            $customer = Customer::factory()->create(array_merge([
                'tenant_id' => $tenant->id, 'name' => 'Ali Trading', 'email' => 'ali@pelanggan.my', 'phone' => null, 'mobile' => null,
            ], $customer));

            return Invoice::factory()->create(array_merge([
                'tenant_id' => $tenant->id,
                'customer_id' => $customer->id,
                'status' => 'posted',
                'date' => now()->subDays($daysOverdue + 30),
                'due_date' => now()->subDays($daysOverdue)->toDateString(),
                'total' => 100,
                'paid_amount' => 0,
                'outstanding_amount' => 100,
            ], $attributes));
        });
    }

    private function task(Invoice $invoice, int $offset = 7, $dueOn = null, string $status = 'open'): ReminderTask
    {
        return TenantContext::run($invoice->tenant, fn () => ReminderTask::create([
            'tenant_id' => $invoice->tenant_id,
            'invoice_id' => $invoice->id,
            'customer_id' => $invoice->customer_id,
            'offset' => $offset,
            'due_on' => ($dueOn ?? now())->toDateString(),
            'status' => $status,
        ]));
    }
}
