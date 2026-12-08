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
        $this->assertTrue(auth()->user()->fresh()->hasVerifiedEmail());
        Notification::assertNotSentTo(auth()->user(), VerifyEmail::class);
        $this->get('/dashboard')->assertOk();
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
        $this->assertTrue(auth()->user()->fresh()->hasVerifiedEmail());
        Notification::assertNotSentTo(auth()->user(), VerifyEmail::class);
        Notification::assertSentTo(auth()->user(), TrialStartedNotification::class);
        $this->assertDatabaseHas('user_subscriptions', [
            'user_id' => auth()->id(),
            'price' => 990,
            'billing_cycle' => 'yearly',
        ]);
    }
}
