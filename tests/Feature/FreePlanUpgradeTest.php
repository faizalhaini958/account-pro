<?php

namespace Tests\Feature;

use App\Models\PaymentGateway;
use App\Models\SubscriptionPlan;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserSubscription;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class FreePlanUpgradeTest extends TestCase
{
    private User $user;

    private SubscriptionPlan $free;

    private SubscriptionPlan $basic;

    private PaymentGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', ':memory:');
        DB::purge('sqlite');
        $this->createIsolatedSchema();
        $this->free = SubscriptionPlan::create(['code' => 'free', 'name' => 'Free', 'price_monthly' => 0, 'price_yearly' => 0, 'is_active' => true]);
        $this->basic = SubscriptionPlan::create(['code' => 'basic', 'name' => 'Basic', 'price_monthly' => 49, 'price_yearly' => 470, 'is_active' => true]);
        $this->user = User::factory()->create(['status' => 'active']);
        UserSubscription::create([
            'user_id' => $this->user->id, 'plan_id' => $this->free->id,
            'status' => 'active', 'billing_cycle' => 'monthly', 'price' => 0,
            'starts_at' => now(), 'ends_at' => null,
        ]);
        $this->gateway = PaymentGateway::create([
            'code' => 'chip', 'name' => 'CHIP', 'is_active' => true,
            'is_sandbox' => true, 'config' => ['brand_id' => 'brand', 'api_key' => 'test-key'],
        ]);
    }

    public function test_checkout_charges_selected_paid_plan_and_keeps_free_until_verified(): void
    {
        Http::fake(['gate.chip-in.asia/api/v1/purchases/' => Http::response([
            'id' => 'purchase-1', 'checkout_url' => 'https://example.test/pay',
        ])]);

        $this->actingAs($this->user)->withHeader('X-Inertia', 'true')->post(route('checkout.store'), [
            'gateway' => 'chip', 'plan_id' => $this->basic->id, 'billing_cycle' => 'yearly',
        ])->assertHeader('X-Inertia-Location', 'https://example.test/pay');

        $payment = Transaction::firstOrFail();
        $this->assertSame($this->basic->id, $payment->plan_id);
        $this->assertSame('470.00', $payment->amount);
        $this->assertSame('yearly', $payment->metadata['billing_cycle']);
        $this->assertSame($this->free->id, $this->user->subscription()->first()->plan_id);
        Http::assertSent(fn ($request) => $request['purchase']['products'][0]['price'] === 47000);
    }

    public function test_verified_callback_upgrades_once_and_failed_payment_does_not_upgrade(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        $payment = Transaction::create([
            'user_id' => $this->user->id, 'plan_id' => $this->basic->id,
            'gateway' => 'chip', 'transaction_id' => 'purchase-2',
            'amount' => 49, 'currency' => 'MYR', 'status' => 'pending',
            'metadata' => ['billing_cycle' => 'monthly'],
        ]);

        $chipStatus = 'failed';
        Http::fake(['gate.chip-in.asia/api/v1/purchases/purchase-2/' => function () use (&$chipStatus) {
            return Http::response($this->chipPurchase($chipStatus));
        }]);
        $this->post(route('checkout.callback', 'chip'), ['id' => 'purchase-2'])->assertOk();
        $this->assertSame($this->free->id, $this->user->subscription()->first()->plan_id);

        $chipStatus = 'paid';
        $this->post(route('checkout.callback', 'chip'), ['id' => 'purchase-2'])->assertOk();
        $subscription = $this->user->subscription()->first();
        $this->assertSame($this->basic->id, $subscription->plan_id);
        $this->assertSame('49.00', $subscription->price);
        $endsAt = $subscription->ends_at;

        $this->post(route('checkout.callback', 'chip'), ['id' => 'purchase-2'])->assertOk();
        $this->assertSame($endsAt->toDateTimeString(), $subscription->fresh()->ends_at->toDateTimeString());
        $this->assertSame('success', $payment->fresh()->status);

        // P3-09: one payment row, linked to the subscription, with paid_at, and the success email sent once.
        $this->assertSame(1, Transaction::count());
        $this->assertSame($subscription->id, $payment->fresh()->subscription_id);
        $this->assertNotNull($payment->fresh()->paid_at);
        \Illuminate\Support\Facades\Notification::assertSentToTimes($this->user, \App\Notifications\PaymentSuccessfulNotification::class, 1);
    }

    public function test_mismatched_gateway_amount_never_upgrades(): void
    {
        Transaction::create([
            'user_id' => $this->user->id, 'plan_id' => $this->basic->id,
            'gateway' => 'chip', 'transaction_id' => 'purchase-2',
            'amount' => 49, 'currency' => 'MYR', 'status' => 'pending',
            'metadata' => ['billing_cycle' => 'monthly'],
        ]);
        Http::fake(['gate.chip-in.asia/api/v1/purchases/purchase-2/' => Http::response($this->chipPurchase('paid', 100))]);

        $this->post(route('checkout.callback', 'chip'), ['id' => 'purchase-2'])->assertStatus(422);
        $this->assertSame($this->free->id, $this->user->subscription()->first()->plan_id);
    }

    public function test_success_redirect_verifies_own_purchase_and_activates_the_selected_plan(): void
    {
        Transaction::create([
            'user_id' => $this->user->id, 'plan_id' => $this->basic->id,
            'gateway' => 'chip', 'transaction_id' => 'purchase-2',
            'amount' => 49, 'currency' => 'MYR', 'status' => 'pending',
            'metadata' => ['billing_cycle' => 'monthly'],
        ]);
        Http::fake(['gate.chip-in.asia/api/v1/purchases/purchase-2/' => Http::response($this->chipPurchase('paid'))]);

        $other = User::factory()->create(['status' => 'active']);
        $this->actingAs($other)->get(route('subscription.payment.success', ['id' => 'purchase-2']))->assertRedirect(route('dashboard'));
        $this->assertSame($this->free->id, $this->user->subscription()->first()->plan_id);

        $this->actingAs($this->user)->get(route('subscription.payment.success', ['id' => 'purchase-2']))->assertRedirect(route('dashboard'));
        $this->assertSame($this->basic->id, $this->user->subscription()->first()->plan_id);
    }

    private function chipPurchase(string $status, int $amount = 4900): array
    {
        return [
            'id' => 'purchase-2', 'status' => $status,
            'payment' => ['amount' => $amount],
            'purchase' => ['currency' => 'MYR'],
        ];
    }

    private function createIsolatedSchema(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->string('password');
            $table->string('status')->default('active');
            $table->boolean('is_super_admin')->default(false);
            $table->foreignId('current_tenant_id')->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->timestamp('banned_at')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });
        Schema::create('tenants', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->softDeletes();
        });
        Schema::create('tenant_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id');
            $table->foreignId('user_id');
            $table->foreignId('role_id')->nullable();
            $table->boolean('is_active')->default(true);
        });
        Schema::create('subscription_plans', function (Blueprint $table) {
            $table->id();
            $table->string('code');
            $table->string('name');
            $table->decimal('price_monthly', 10, 2);
            $table->decimal('price_yearly', 10, 2);
            $table->boolean('is_active');
            $table->timestamps();
        });
        Schema::create('user_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id');
            $table->foreignId('plan_id');
            $table->string('status');
            $table->string('billing_cycle');
            $table->decimal('price', 10, 2)->nullable();
            $table->timestamp('starts_at');
            $table->timestamp('ends_at')->nullable();
            $table->timestamp('trial_ends_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('payment_gateway')->nullable();
            $table->string('gateway_subscription_id')->nullable();
            $table->timestamps();
        });
        Schema::create('payment_gateways', function (Blueprint $table) {
            $table->id();
            $table->string('code');
            $table->string('name');
            $table->boolean('is_active');
            $table->boolean('is_sandbox');
            $table->json('config')->nullable();
            $table->json('supported_currencies')->nullable();
            $table->decimal('min_amount', 10, 2)->nullable();
            $table->decimal('max_amount', 10, 2)->nullable();
            $table->timestamps();
        });
        Schema::create('transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id');
            $table->foreignId('plan_id');
            $table->foreignId('subscription_id')->nullable();
            $table->string('gateway');
            $table->string('transaction_id');
            $table->decimal('amount', 10, 2);
            $table->string('currency');
            $table->string('status');
            $table->json('metadata')->nullable();
            $table->json('gateway_response')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
        });
    }
}
