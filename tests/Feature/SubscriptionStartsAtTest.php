<?php

namespace Tests\Feature;

use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Models\UserSubscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * user_subscriptions.starts_at was a NOT NULL TIMESTAMP created without a default. On MariaDB/MySQL
 * with explicit_defaults_for_timestamp off, that column silently gets ON UPDATE CURRENT_TIMESTAMP,
 * so every update to a subscription (renewal, expiry, cancellation) reset its start date.
 */
class SubscriptionStartsAtTest extends TestCase
{
    use RefreshDatabase;

    public function test_updating_a_subscription_keeps_its_start_date(): void
    {
        $user = User::factory()->create();
        $plan = SubscriptionPlan::create(['code' => 'test-basic', 'name' => 'Basic']);

        $subscription = UserSubscription::create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'billing_cycle' => 'monthly',
            'starts_at' => '2026-01-15 09:00:00',
            'ends_at' => '2026-02-15 09:00:00',
        ]);

        $this->travel(5)->minutes();
        $subscription->update(['status' => 'cancelled', 'cancelled_at' => now()]);

        $this->assertSame('2026-01-15 09:00:00', $subscription->fresh()->starts_at->format('Y-m-d H:i:s'));
    }

    public function test_the_column_has_no_on_update_clause(): void
    {
        $definition = DB::selectOne('SHOW CREATE TABLE user_subscriptions')->{'Create Table'};
        $line = collect(explode("\n", $definition))->first(fn ($l) => str_contains($l, '`starts_at`'));

        $this->assertNotNull($line);
        $this->assertStringNotContainsStringIgnoringCase('on update', $line);
    }
}
