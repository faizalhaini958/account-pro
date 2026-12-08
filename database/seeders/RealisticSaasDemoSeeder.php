<?php

namespace Database\Seeders;

use App\Models\PaymentTransaction;
use App\Models\Role;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserSubscription;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class RealisticSaasDemoSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {
            $this->call(SubscriptionPlanSeeder::class);

            $ownerRole = Role::where('slug', 'owner')->firstOrFail();
            $adminRole = Role::where('slug', 'admin')->firstOrFail();
            $plans = SubscriptionPlan::whereIn('code', ['free', 'basic', 'pro', 'enterprise'])
                ->get()
                ->keyBy('code');

            $faizalTenant = Tenant::firstOrCreate(
                ['slug' => 'demo-company-sdn-bhd'],
                [
                    'name' => 'Demo Company Sdn Bhd',
                    'ssm_number' => '202401001234',
                    'email' => 'faizal@example.com',
                    'country' => 'Malaysia',
                    'currency' => 'MYR',
                    'timezone' => 'Asia/Kuala_Lumpur',
                    'financial_year_start' => now()->startOfYear(),
                    'sst_enabled' => true,
                    'sst_rate' => 0.06,
                    'is_active' => true,
                ]
            );

            $adminTenant = Tenant::firstOrCreate(
                ['slug' => 'admin-clean-workspace'],
                [
                    'name' => 'Admin Clean Workspace',
                    'ssm_number' => 'ADMIN-DEMO',
                    'email' => 'admin@example.com',
                    'country' => 'Malaysia',
                    'currency' => 'MYR',
                    'timezone' => 'Asia/Kuala_Lumpur',
                    'financial_year_start' => now()->startOfYear(),
                    'is_active' => true,
                ]
            );

            $admin = $this->upsertUser('admin@example.com', 'Admin User', true, 'active', $adminTenant, $adminRole);
            $faizal = $this->upsertUser('faizal@example.com', 'Faizal Haini', false, 'active', $faizalTenant, $ownerRole);

            DB::table('tenant_user')
                ->where('tenant_id', $faizalTenant->id)
                ->where('user_id', $admin->id)
                ->delete();

            $this->syncSubscription($admin, $plans['free'], 'active', 'monthly', 0, false);
            $this->syncSubscription($faizal, $plans['pro'], 'active', 'yearly', (float) $plans['pro']->price_yearly, true, 0);

            $oldPlaceholderTenants = Tenant::withTrashed()
                ->where('slug', 'like', 'demo-registered-user-%')
                ->get();

            foreach ($oldPlaceholderTenants as $tenant) {
                DB::table('tenant_user')->where('tenant_id', $tenant->id)->delete();
                $tenant->forceDelete();
            }

            $profiles = $this->profiles();
            $existingDemoUsers = User::whereNotIn('email', [
                    'admin@example.com',
                    'faizal@example.com',
                    'contact.digit360@gmail.com',
                ])
                ->orderBy('id')
                ->limit(147)
                ->get();

            for ($i = 0; $i < 147; $i++) {
                $profile = $profiles[$i];
                $user = $existingDemoUsers[$i] ?? new User();
                $user->forceFill([
                    'name' => $profile['name'],
                    'email' => $profile['email'],
                    'password' => Hash::make('password'),
                    'email_verified_at' => $profile['verified'] ? now()->subDays($profile['age']) : null,
                    'status' => $profile['status'],
                    'is_super_admin' => false,
                    'banned_at' => $profile['status'] === 'banned' ? now()->subDays(9) : null,
                    'ban_reason' => $profile['status'] === 'banned' ? 'Demo: payment dispute or policy review' : null,
                    'created_at' => now()->subDays($profile['age']),
                    'updated_at' => now()->subDays(min($profile['age'], 8)),
                ])->save();

                $tenant = Tenant::updateOrCreate(
                    ['slug' => $profile['slug']],
                    [
                        'name' => $profile['company'],
                        'ssm_number' => $profile['ssm'],
                        'email' => $profile['company_email'],
                        'phone' => $profile['phone'],
                        'city' => $profile['city'],
                        'state' => $profile['state'],
                        'country' => 'Malaysia',
                        'currency' => 'MYR',
                        'timezone' => 'Asia/Kuala_Lumpur',
                        'financial_year_start' => now()->startOfYear(),
                        'sst_enabled' => $profile['sst'],
                        'sst_rate' => 0.06,
                        'is_active' => $profile['status'] !== 'inactive',
                        'created_at' => now()->subDays($profile['age']),
                        'updated_at' => now()->subDays(min($profile['age'], 8)),
                    ]
                );

                $user->forceFill(['current_tenant_id' => $tenant->id])->save();
                DB::table('tenant_user')
                    ->where('user_id', $user->id)
                    ->where('tenant_id', '!=', $tenant->id)
                    ->delete();

                DB::table('tenant_user')->updateOrInsert(
                    ['tenant_id' => $tenant->id, 'user_id' => $user->id],
                    [
                        'role_id' => $ownerRole->id,
                        'is_active' => $profile['status'] === 'active',
                        'created_at' => now()->subDays($profile['age']),
                        'updated_at' => now()->subDays(min($profile['age'], 8)),
                    ]
                );

                $this->syncSubscription(
                    $user,
                    $plans[$profile['plan']],
                    $profile['subscription_status'],
                    $profile['cycle'],
                    $profile['price'],
                    $profile['paid'],
                    $i + 1
                );
            }

            User::where('email', 'contact.digit360@gmail.com')->delete();
        });
    }

    private function upsertUser(string $email, string $name, bool $superAdmin, string $status, Tenant $tenant, Role $role): User
    {
        $user = User::updateOrCreate(
            ['email' => $email],
            ['name' => $name, 'status' => $status, 'is_super_admin' => $superAdmin]
        );

        $user->forceFill([
            'password' => Hash::make('password'),
            'email_verified_at' => now(),
            'current_tenant_id' => $tenant->id,
            'status' => $status,
            'is_super_admin' => $superAdmin,
            'banned_at' => null,
            'ban_reason' => null,
        ])->save();

        DB::table('tenant_user')->updateOrInsert(
            ['tenant_id' => $tenant->id, 'user_id' => $user->id],
            ['role_id' => $role->id, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]
        );

        $user->clearPermissionCache();

        return $user;
    }

    private function syncSubscription(
        User $user,
        SubscriptionPlan $plan,
        string $status,
        string $cycle,
        float $price,
        bool $createPayments,
        int $seed = 0
    ): void {
        UserSubscription::where('user_id', $user->id)->delete();
        PaymentTransaction::where('user_id', $user->id)->delete();
        Transaction::where('user_id', $user->id)->delete();

        $startsAt = now()->subDays(20 + ($seed % 210));
        $endsAt = match ($status) {
            'expired' => now()->subDays(3 + ($seed % 45)),
            'cancelled' => now()->addDays(7 + ($seed % 20)),
            'suspended' => now()->addDays(10 + ($seed % 30)),
            default => $cycle === 'yearly' ? $startsAt->copy()->addYear() : now()->addDays(20 + ($seed % 25)),
        };

        $subscription = UserSubscription::create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'status' => $status,
            'billing_cycle' => $cycle,
            'price' => $price,
            'starts_at' => $startsAt,
            'ends_at' => $plan->code === 'free' ? null : $endsAt,
            'trial_ends_at' => $plan->code === 'free' ? null : $startsAt->copy()->addDays(14),
            'cancelled_at' => $status === 'cancelled' ? now()->subDays(2 + ($seed % 14)) : null,
            'metadata' => ['demo_seed' => 'realistic-saas'],
        ]);

        if (! $createPayments || $price <= 0) {
            return;
        }

        $gateway = $seed % 3 === 0 ? 'chip' : 'kipple_pay';
        $paymentCount = $cycle === 'yearly' ? 1 : 1 + ($seed % 5);

        for ($i = 0; $i < $paymentCount; $i++) {
            $paidAt = now()
                ->startOfMonth()
                ->addDays(($seed + ($i * 7)) % max(1, now()->day))
                ->setTime(9 + ($seed % 9), ($seed * 7) % 60);

            if ($i > 0) {
                $paidAt = $paidAt->copy()->subMonths($i);
            }

            $reference = 'BK-' . now()->format('Ym') . '-' . str_pad((string) $user->id, 5, '0', STR_PAD_LEFT) . '-' . $i;

            PaymentTransaction::create([
                'user_id' => $user->id,
                'subscription_id' => $subscription->id,
                'gateway_code' => $gateway,
                'gateway_transaction_id' => strtoupper($gateway) . '-' . $reference,
                'gateway_reference' => $reference,
                'amount' => $price,
                'currency' => 'MYR',
                'status' => 'completed',
                'type' => 'subscription',
                'description' => "{$plan->name} {$cycle} subscription",
                'gateway_response' => ['demo' => true, 'paid_at' => $paidAt->toDateTimeString()],
                'metadata' => ['plan_code' => $plan->code, 'billing_cycle' => $cycle],
                'paid_at' => $paidAt,
                'created_at' => $paidAt,
                'updated_at' => $paidAt,
            ]);

            Transaction::create([
                'user_id' => $user->id,
                'plan_id' => $plan->id,
                'gateway' => $gateway,
                'transaction_id' => $reference,
                'amount' => $price,
                'currency' => 'MYR',
                'status' => 'success',
                'metadata' => ['demo' => true, 'subscription_id' => $subscription->id],
                'created_at' => $paidAt,
                'updated_at' => $paidAt,
            ]);
        }

        if ($seed % 9 === 0) {
            PaymentTransaction::create([
                'user_id' => $user->id,
                'subscription_id' => $subscription->id,
                'gateway_code' => $gateway,
                'gateway_reference' => 'PENDING-' . $user->id,
                'amount' => $price,
                'currency' => 'MYR',
                'status' => 'pending',
                'type' => 'subscription',
                'description' => "{$plan->name} renewal pending",
                'metadata' => ['demo' => true],
                'created_at' => now()->subHours($seed % 48),
                'updated_at' => now()->subHours($seed % 48),
            ]);
        }
    }

    private function profiles(): array
    {
        $firstNames = [
            'Aina', 'Farhan', 'Nurul', 'Amirul', 'Siti', 'Hakim', 'Maisarah', 'Zulkifli', 'Yasmin', 'Hafiz',
            'Mei Lin', 'Wei Jian', 'Suresh', 'Priya', 'Arvind', 'Devi', 'Syafiq', 'Nadia', 'Daniel', 'Michelle',
            'Azlan', 'Irfan', 'Liyana', 'Aqilah', 'Kavitha', 'Ramesh', 'Jonathan', 'Chong Wei', 'Anis', 'Fatin',
        ];
        $lastNames = [
            'Rahman', 'Ismail', 'Hassan', 'Ibrahim', 'Othman', 'Yusof', 'Salleh', 'Aziz', 'Lim', 'Tan',
            'Lee', 'Wong', 'Nair', 'Subramaniam', 'Kaur', 'Singh', 'Abdullah', 'Hamid', 'Khalid', 'Mahmud',
        ];
        $businessWords = [
            'Maju', 'Cahaya', 'Bistari', 'Jaya', 'Sentosa', 'Wawasan', 'Makmur', 'Amanah', 'Bestari', 'Prima',
            'Seri', 'Nusantara', 'Cemerlang', 'Gemilang', 'Dinamik', 'Borneo', 'Pantai', 'Metro', 'Citra', 'Rimbun',
        ];
        $industries = [
            ['Trading', 'basic'], ['Resources', 'basic'], ['Services', 'pro'], ['Food Industries', 'basic'],
            ['Digital Solutions', 'pro'], ['Logistics', 'enterprise'], ['Construction', 'pro'], ['Retail', 'basic'],
            ['Consulting', 'pro'], ['Healthcare Supplies', 'enterprise'], ['Cafe', 'free'], ['Workshop', 'basic'],
        ];
        $cities = [
            ['Kota Bharu', 'Kelantan'], ['Tanah Merah', 'Kelantan'], ['Machang', 'Kelantan'], ['Shah Alam', 'Selangor'],
            ['Petaling Jaya', 'Selangor'], ['Kuala Lumpur', 'W.P. Kuala Lumpur'], ['Cyberjaya', 'Selangor'],
            ['Johor Bahru', 'Johor'], ['Ipoh', 'Perak'], ['Kuantan', 'Pahang'], ['Kota Kinabalu', 'Sabah'],
            ['Kuching', 'Sarawak'], ['George Town', 'Pulau Pinang'], ['Alor Setar', 'Kedah'],
        ];
        $statuses = array_merge(array_fill(0, 121, 'active'), array_fill(0, 10, 'pending'), array_fill(0, 9, 'inactive'), array_fill(0, 7, 'banned'));
        $plans = array_merge(array_fill(0, 39, 'free'), array_fill(0, 61, 'basic'), array_fill(0, 36, 'pro'), array_fill(0, 11, 'enterprise'));
        $subscriptionStatuses = array_merge(array_fill(0, 118, 'active'), array_fill(0, 12, 'expired'), array_fill(0, 10, 'cancelled'), array_fill(0, 7, 'suspended'));

        $profiles = [];

        for ($i = 0; $i < 147; $i++) {
            $name = $firstNames[$i % count($firstNames)] . ' ' . $lastNames[($i * 3) % count($lastNames)];
            $industry = $industries[$i % count($industries)];
            $company = $businessWords[$i % count($businessWords)] . ' ' . $businessWords[($i + 7) % count($businessWords)] . ' ' . $industry[0] . ' Sdn Bhd';
            $cityState = $cities[$i % count($cities)];
            $plan = $plans[$i] ?? $industry[1];
            $cycle = $i % 6 === 0 && $plan !== 'free' ? 'yearly' : 'monthly';
            $price = $this->priceFor($plan, $cycle);
            $emailLocal = Str::slug($name, '.');
            $domain = Str::slug(str_replace(' Sdn Bhd', '', $company), '') . '.my';

            $profiles[] = [
                'name' => $name,
                'email' => "{$emailLocal}{$i}@{$domain}",
                'company' => $company,
                'company_email' => 'accounts@' . $domain,
                'phone' => '01' . (($i % 8) + 1) . str_pad((string) (2200000 + ($i * 3179)), 7, '0', STR_PAD_LEFT),
                'city' => $cityState[0],
                'state' => $cityState[1],
                'slug' => 'customer-' . str_pad((string) ($i + 1), 3, '0') . '-' . Str::slug($company),
                'ssm' => '20' . (20 + ($i % 6)) . str_pad((string) (100000 + $i), 8, '0', STR_PAD_LEFT),
                'sst' => $i % 4 === 0,
                'status' => $statuses[$i],
                'verified' => $i % 11 !== 0,
                'age' => 5 + (($i * 11) % 360),
                'plan' => $plan,
                'cycle' => $cycle,
                'price' => $price,
                'subscription_status' => $plan === 'free' ? 'active' : $subscriptionStatuses[$i],
                'paid' => $plan !== 'free' && in_array($subscriptionStatuses[$i], ['active', 'cancelled', 'expired'], true),
            ];
        }

        return $profiles;
    }

    private function priceFor(string $plan, string $cycle): float
    {
        return match ($plan) {
            'basic' => $cycle === 'yearly' ? 470.00 : 49.00,
            'pro' => $cycle === 'yearly' ? 950.00 : 99.00,
            'enterprise' => $cycle === 'yearly' ? 2390.00 : 249.00,
            default => 0.00,
        };
    }
}
