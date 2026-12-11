<?php

namespace Tests\Feature;

use App\Mail\PaymentReminderMail;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserSubscription;
use App\Notifications\SubscriptionExpiredNotification;
use App\Notifications\TrialEndingNotification;
use App\Services\TenantContext;
use App\Support\SchedulerHealth;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\CreatesTenantMembers;
use Tests\TestCase;

/** P3-07 / P3-08 */
class ScheduledCommandsTest extends TestCase
{
    use CreatesTenantMembers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->seed(\Database\Seeders\SubscriptionPlanSeeder::class);
    }

    // ---- invoices:payment-reminders -------------------------------------------------------

    private function tenantWithReminders(bool $enabled = true): Tenant
    {
        $tenant = Tenant::factory()->create();
        $tenant->forceFill(['settings' => array_merge($tenant->settings ?? [], ['reminders' => ['payment_reminders' => $enabled]])])->save();

        return $tenant;
    }

    private function invoice(Tenant $tenant, string $status, int $daysOverdue, float $outstanding = 100, ?string $email = 'pelanggan@example.test'): Invoice
    {
        return TenantContext::run($tenant, function () use ($tenant, $status, $daysOverdue, $outstanding, $email) {
            $customer = Customer::factory()->create(['tenant_id' => $tenant->id, 'email' => $email]);

            return Invoice::factory()->create([
                'tenant_id' => $tenant->id,
                'customer_id' => $customer->id,
                'status' => $status,
                'date' => now()->subDays($daysOverdue + 30),
                'due_date' => now()->subDays($daysOverdue)->toDateString(),
                'total' => 100,
                'outstanding_amount' => $outstanding,
            ]);
        });
    }

    public function test_payment_reminders_select_only_overdue_open_invoices_of_opted_in_companies(): void
    {
        Mail::fake();
        $tenant = $this->tenantWithReminders();
        $posted = $this->invoice($tenant, 'posted', 8);
        $partial = $this->invoice($tenant, 'partial', 15, 40);
        $paid = $this->invoice($tenant, 'paid', 20, 0);
        $draft = $this->invoice($tenant, 'draft', 20);
        $void = $this->invoice($tenant, 'void', 20);
        $recent = $this->invoice($tenant, 'posted', 3);
        $noEmail = $this->invoice($tenant, 'posted', 20, 100, null);
        $optedOut = $this->invoice($this->tenantWithReminders(false), 'posted', 20);

        $this->artisan('invoices:payment-reminders')->assertSuccessful();

        Mail::assertQueued(PaymentReminderMail::class, 2);
        Mail::assertQueued(PaymentReminderMail::class, fn ($m) => $m->invoice->is($posted) && $m->daysOverdue === 8);
        Mail::assertQueued(PaymentReminderMail::class, fn ($m) => $m->invoice->is($partial) && $m->daysOverdue === 15);
        foreach ([$paid, $draft, $void, $recent, $noEmail, $optedOut] as $skipped) {
            Mail::assertNotQueued(PaymentReminderMail::class, fn ($m) => $m->invoice->is($skipped));
        }

        $this->assertSame(7, (int) $posted->fresh()->reminder_level);
        $this->assertSame(14, (int) $partial->fresh()->reminder_level);
        $this->assertNotNull($posted->fresh()->last_reminder_sent_at);
    }

    public function test_payment_reminders_are_not_repeated_and_catch_up_once(): void
    {
        Mail::fake();
        $tenant = $this->tenantWithReminders();
        $invoice = $this->invoice($tenant, 'posted', 8);

        $this->artisan('invoices:payment-reminders')->assertSuccessful();
        $this->artisan('invoices:payment-reminders')->assertSuccessful();
        Mail::assertQueued(PaymentReminderMail::class, 1);

        // Scheduler was down for weeks: 40 days overdue → one reminder for the 30-day milestone.
        $invoice->forceFill(['due_date' => now()->subDays(40)->toDateString()])->saveQuietly();
        $this->artisan('invoices:payment-reminders')->assertSuccessful();
        Mail::assertQueued(PaymentReminderMail::class, 2);
        $this->assertSame(30, (int) $invoice->fresh()->reminder_level);
    }

    public function test_payment_reminder_email_renders_with_real_invoice_fields(): void
    {
        $tenant = $this->tenantWithReminders();
        $invoice = $this->invoice($tenant, 'posted', 8, 75.5);

        $html = TenantContext::run($tenant, fn () => (new PaymentReminderMail($invoice, $invoice->customer, 8))->render());

        $this->assertStringContainsString($invoice->number, $html);
        $this->assertStringContainsString('75.50', $html);
    }

    // ---- subscriptions:trial-reminders ----------------------------------------------------

    private function trial(int $daysLeft): UserSubscription
    {
        return UserSubscription::create([
            'user_id' => User::factory()->create()->id,
            'plan_id' => SubscriptionPlan::where('code', 'basic')->value('id'),
            'status' => 'active', // registration creates trials as active
            'billing_cycle' => 'monthly',
            'starts_at' => now()->subDays(14 - $daysLeft),
            'ends_at' => now()->addDays($daysLeft)->addHour(),
            'trial_ends_at' => now()->addDays($daysLeft)->addHour(),
        ]);
    }

    public function test_trial_reminders_find_active_trials_by_date_and_send_once_per_milestone(): void
    {
        Notification::fake();
        $soon = $this->trial(2);
        $later = $this->trial(10);
        $paid = $this->trial(2);
        $paid->forceFill(['trial_ends_at' => null])->save();

        $this->artisan('subscriptions:trial-reminders')->assertSuccessful();
        $this->artisan('subscriptions:trial-reminders')->assertSuccessful();

        Notification::assertSentTo($soon->user, TrialEndingNotification::class, 1);
        Notification::assertNotSentTo($later->user, TrialEndingNotification::class);
        Notification::assertNotSentTo($paid->user, TrialEndingNotification::class);
        $this->assertSame(3, (int) $soon->fresh()->trial_reminder_days_sent);
    }

    // ---- subscriptions:expire -------------------------------------------------------------

    public function test_expire_marks_ended_subscriptions_notifies_and_downgrades_when_usage_fits_free(): void
    {
        Notification::fake();
        $tenant = Tenant::factory()->create();
        $owner = $this->memberWithRole($tenant, 'owner');
        $ended = $this->subscribe($owner, 'basic', ['ends_at' => now()->subDay()]);

        $this->artisan('subscriptions:expire')->assertSuccessful();

        $this->assertSame('expired', $ended->fresh()->status);
        Notification::assertSentTo($owner, SubscriptionExpiredNotification::class);
        $this->assertSame('free', $owner->fresh()->activeSubscription->plan->code);
    }

    public function test_expire_leaves_over_limit_accounts_without_an_active_plan(): void
    {
        Notification::fake();
        $tenant = Tenant::factory()->create();
        $owner = $this->memberWithRole($tenant, 'owner');
        $this->memberWithRole($tenant, 'viewer'); // 2 users > Free's 1
        $this->subscribe($owner, 'basic', ['ends_at' => now()->subDay()]);

        $this->artisan('subscriptions:expire')->assertSuccessful();

        $this->assertNull($owner->fresh()->activeSubscription);
    }

    public function test_expire_ignores_running_and_open_ended_subscriptions(): void
    {
        Notification::fake();
        $running = $this->subscribe(User::factory()->create(), 'basic', ['ends_at' => now()->addDay()]);
        $free = $this->subscribe(User::factory()->create(), 'free', ['ends_at' => null]);

        $this->artisan('subscriptions:expire')->assertSuccessful();

        $this->assertSame('active', $running->fresh()->status);
        $this->assertSame('active', $free->fresh()->status);
        Notification::assertNothingSent();
    }

    // ---- scheduler ------------------------------------------------------------------------

    public function test_schedule_runs_the_worker_heartbeat_and_all_jobs(): void
    {
        $commands = collect(app(Schedule::class)->events())->map(fn ($e) => $e->command ?? $e->description)->implode("\n");

        foreach (['queue:work --stop-when-empty', 'scheduler-heartbeat', 'queue:prune-failed', 'subscriptions:expire',
            'subscriptions:trial-reminders', 'invoices:payment-reminders', 'inventory:verify'] as $expected) {
            $this->assertStringContainsString($expected, $commands);
        }
    }

    public function test_heartbeat_is_shown_on_the_admin_dashboard(): void
    {
        $admin = User::factory()->create(['is_super_admin' => true]);

        $this->actingAs($admin)->get(route('admin.dashboard'))
            ->assertInertia(fn ($page) => $page->where('scheduler.stale', true));

        SchedulerHealth::beat();

        $this->actingAs($admin)->get(route('admin.dashboard'))
            ->assertInertia(fn ($page) => $page->where('scheduler.stale', false)->has('scheduler.last_run'));
    }
}
