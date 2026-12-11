<?php

namespace Tests\Feature;

use App\Models\SubscriptionPlan;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserSubscription;
use App\Notifications\PaymentFailedNotification;
use App\Notifications\PaymentSuccessfulNotification;
use App\Services\SubscriptionPaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** P3-09 */
class PaymentModelUnifiedTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private SubscriptionPlan $basic;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\SubscriptionPlanSeeder::class);
        $this->basic = SubscriptionPlan::where('code', 'basic')->firstOrFail();
        $this->user = User::factory()->create();
        UserSubscription::create([
            'user_id' => $this->user->id, 'plan_id' => SubscriptionPlan::where('code', 'free')->value('id'),
            'status' => 'active', 'billing_cycle' => 'monthly', 'price' => 0, 'starts_at' => now(),
        ]);
    }

    private function pending(string $id = 'purchase-1'): Transaction
    {
        return Transaction::create([
            'user_id' => $this->user->id, 'plan_id' => $this->basic->id, 'gateway' => 'chip',
            'transaction_id' => $id, 'amount' => 49, 'currency' => 'MYR', 'status' => 'pending',
            'metadata' => ['billing_cycle' => 'monthly'],
        ]);
    }

    public function test_successful_payment_emails_once_and_counts_as_revenue(): void
    {
        Notification::fake();
        $payment = $this->pending();

        app(SubscriptionPaymentService::class)->process($payment, 'success', '49.00', 'MYR');
        app(SubscriptionPaymentService::class)->process($payment, 'success', '49.00', 'MYR');

        Notification::assertSentToTimes($this->user, PaymentSuccessfulNotification::class, 1);
        $this->assertSame(1, Transaction::count());

        $admin = User::factory()->create(['is_super_admin' => true]);
        $this->actingAs($admin)->get(route('admin.dashboard'))
            ->assertInertia(fn ($page) => $page->where('revenueThisMonth', fn ($v) => (float) $v === 49.0)
                ->where('recentTransactions.0.status', 'success'));
    }

    public function test_failed_payment_sends_the_failure_email(): void
    {
        Notification::fake();
        $payment = $this->pending();

        app(SubscriptionPaymentService::class)->process($payment, 'failed', '49.00', 'MYR');

        Notification::assertSentTo($this->user, PaymentFailedNotification::class);
        Notification::assertNotSentTo($this->user, PaymentSuccessfulNotification::class);
    }

    public function test_success_email_renders_with_the_transaction(): void
    {
        $payment = $this->pending();
        app(SubscriptionPaymentService::class)->process($payment, 'success', '49.00', 'MYR');

        $subscription = $this->user->subscription()->first();
        $mail = (new PaymentSuccessfulNotification($subscription, $subscription->plan, $payment->fresh()))->toMail($this->user);

        $this->assertStringContainsString('purchase-1', (string) $mail->render());
    }

    public function test_migration_copies_payment_transactions_rows(): void
    {
        $subscription = $this->user->subscription()->first();
        DB::table('payment_transactions')->insert([
            'user_id' => $this->user->id, 'subscription_id' => $subscription->id, 'gateway_code' => 'chip',
            'gateway_transaction_id' => 'legacy-1', 'amount' => 99, 'currency' => 'MYR', 'status' => 'completed',
            'type' => 'subscription', 'paid_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $migration = require database_path('migrations/2026_12_13_000003_unify_payment_transactions.php');
        // Data step only: running the DDL inside a test would commit the test transaction (MySQL).
        $migration->copyLegacyRows();
        $migration->copyLegacyRows();

        $copied = Transaction::where('transaction_id', 'legacy-1')->sole();
        $this->assertSame('success', $copied->status);
        $this->assertSame($subscription->plan_id, $copied->plan_id);
        $this->assertNotNull($copied->paid_at);
    }
}
