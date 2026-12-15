<?php

namespace Tests\Feature\Auth;

use App\Models\SubscriptionPlan;
use App\Notifications\TrialStartedNotification;
use App\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_screen_can_be_rendered(): void
    {
        $response = $this->get('/register');

        $response->assertStatus(200);
    }

    public function test_new_users_can_register(): void
    {
        Notification::fake();

        SubscriptionPlan::create([
            'code' => 'free',
            'name' => 'Free',
            'price_monthly' => 0,
            'price_yearly' => 0,
            'is_active' => true,
        ]);

        $response = $this->post('/register', [
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            'plan_code' => 'free',
            'billing_cycle' => 'monthly',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('dashboard', absolute: false));
        // P3-10: the email must be verified before the app opens.
        $this->assertFalse(auth()->user()->fresh()->hasVerifiedEmail());
        Notification::assertSentTo(auth()->user(), VerifyEmail::class);
        $this->get('/dashboard')->assertRedirect(route('verification.notice'));
        $this->get(route('profile.edit'))->assertOk();
        $this->assertDatabaseHas('user_subscriptions', [
            'user_id' => auth()->id(),
            'price' => 0,
            'billing_cycle' => 'monthly',
        ]);
    }

    public function test_paid_plan_registration_stores_the_selected_price(): void
    {
        Notification::fake();

        SubscriptionPlan::create([
            'code' => 'pro',
            'name' => 'Pro',
            'price_monthly' => 99,
            'price_yearly' => 990,
            'is_active' => true,
        ]);

        $response = $this->post('/register', [
            'name' => 'Paid User',
            'email' => 'paid@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            'plan_code' => 'pro',
            'billing_cycle' => 'yearly',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('dashboard', absolute: false));
        $this->assertFalse(auth()->user()->fresh()->hasVerifiedEmail());
        Notification::assertSentTo(auth()->user(), VerifyEmail::class);
        Notification::assertSentTo(auth()->user(), TrialStartedNotification::class);
        $this->assertDatabaseHas('user_subscriptions', [
            'user_id' => auth()->id(),
            'price' => 990,
            'billing_cycle' => 'yearly',
        ]);
    }

    public function test_verification_can_be_switched_off_by_flag(): void
    {
        Notification::fake();
        config(['features.require_email_verification' => false]);
        SubscriptionPlan::create(['code' => 'free', 'name' => 'Free', 'price_monthly' => 0, 'price_yearly' => 0, 'is_active' => true]);

        $this->post('/register', [
            'name' => 'Test User', 'email' => 'flag@example.com', 'password' => 'password',
            'password_confirmation' => 'password', 'plan_code' => 'free', 'billing_cycle' => 'monthly',
        ]);

        $this->assertTrue(auth()->user()->fresh()->hasVerifiedEmail());
        $this->get('/dashboard')->assertRedirect(route('accounting.bank-accounts.index'));
    }

    public function test_inactive_plans_cannot_be_chosen(): void
    {
        SubscriptionPlan::create(['code' => 'legacy', 'name' => 'Legacy', 'price_monthly' => 0, 'price_yearly' => 0, 'is_active' => false]);

        $this->post('/register', [
            'name' => 'Test User', 'email' => 'legacy@example.com', 'password' => 'password',
            'password_confirmation' => 'password', 'plan_code' => 'legacy', 'billing_cycle' => 'monthly',
        ])->assertSessionHasErrors('plan_code');

        $this->assertGuest();
    }

    public function test_registration_is_throttled(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->post('/register', ['email' => "x{$i}@example.com"]);
        }

        $this->post('/register', ['email' => 'x6@example.com'])->assertStatus(429);
    }
}
