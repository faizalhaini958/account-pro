<?php

namespace App\Http\Controllers\Subscription;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\Rule;

use App\Models\PaymentGateway;
use App\Models\SubscriptionPlan;
use Inertia\Inertia;
use Inertia\Response;

class CheckoutController extends Controller
{
    public function index(Request $request): Response|RedirectResponse
    {
        $user = $request->user();
        $subscription = $user->subscription;
        
        // If no subscription, redirect to registration or plans page
        if (!$subscription) {
            return redirect()->route('dashboard'); 
        }

        // Determine the plan to checkout with:
        // 1. Query param 'plan_id' (Change Plan)
        // 2. Current subscription plan (Renewal/Default)
        if ($request->has('plan_id')) {
            $plan = SubscriptionPlan::active()->findOrFail($request->query('plan_id'));
        } else {
            $plan = $subscription->plan;
        }

        if (!$plan || ($plan->price_monthly <= 0 && $plan->price_yearly <= 0)) {
            return redirect()->route('profile.edit')->with('error', 'Please choose a paid plan.');
        }
        
        // Get active gateways
        $gateways = PaymentGateway::active()->where('code', 'chip')->get()->map(function ($gateway) {
            return [
                'code' => $gateway->code,
                'name' => $gateway->name,
                'description' => $gateway->description,
                'is_sandbox' => $gateway->is_sandbox,
            ];
        });

        // Determine billable amount and cycle
        // Keep the selected cycle on the checkout page and submit it with the plan.
        $cycle = $request->query('cycle', $subscription->billing_cycle);
        abort_unless(in_array($cycle, ['monthly', 'yearly'], true), 422);
        $amount = $cycle === 'monthly' ? $plan->price_monthly : $plan->price_yearly;

        return Inertia::render('Subscription/Checkout/Index', [
            'plan' => $plan,
            'gateways' => $gateways,
            'billable_amount' => $amount,
            'billing_cycle' => $cycle,
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'gateway' => ['required', Rule::in(['chip'])],
            'plan_id' => ['required', 'integer', Rule::exists('subscription_plans', 'id')->where('is_active', true)],
            'billing_cycle' => ['required', Rule::in(['monthly', 'yearly'])],
        ]);

        $user = $request->user();
        $subscription = $user->subscription;

        if (!$subscription) {
            return redirect()->route('dashboard');
        }

        $gatewayModel = PaymentGateway::active()->where('code', $validated['gateway'])->firstOrFail();
        $plan = SubscriptionPlan::active()->findOrFail($validated['plan_id']);
        $amount = $validated['billing_cycle'] === 'monthly' ? $plan->price_monthly : $plan->price_yearly;
        if ($amount <= 0 || !$gatewayModel->supportsCurrency('MYR') || !$gatewayModel->isAmountValid((float) $amount)) {
            return back()->withErrors(['plan_id' => 'This plan cannot be paid through the selected gateway.']);
        }

        try {
            $gatewayService = new \App\Services\Payment\ChipGateway($gatewayModel);

            $result = $gatewayService->createPayment(
                $user, 
                $amount, 
                'MYR', 
                ['plan_id' => $plan->id, 'billing_cycle' => $validated['billing_cycle']]
            );

            // Create local transaction record
            if (isset($result['transaction_id'])) {
                 \App\Models\Transaction::create([
                    'user_id' => $user->id,
                    'plan_id' => $plan->id,
                    'gateway' => $gatewayModel->code,
                    'transaction_id' => $result['transaction_id'],
                    'amount' => $amount,
                    'currency' => 'MYR',
                    'status' => 'pending',
                    'metadata' => array_merge($result['metadata'] ?? [], ['billing_cycle' => $validated['billing_cycle']]),
                ]);
            }

            if (isset($result['redirect_url'])) {
                return Inertia::location($result['redirect_url']);
            }

            return back()->with('error', 'Failed to retrieve payment URL.');

        } catch (\Exception $e) {
            return back()->with('error', 'Payment initialization failed: ' . $e->getMessage());
        }
    }
}
