<?php

namespace App\Http\Controllers\Subscription;

use App\Http\Controllers\Controller;
use App\Models\PaymentGateway;
use App\Models\Transaction;
use App\Services\SubscriptionPaymentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;

/**
 * Handles user-facing redirect URLs after payment completion
 *
 * These routes are where users land after completing payment on the gateway.
 * Also verifies payment status directly since callbacks may not always trigger.
 */
class PaymentRedirectController extends Controller
{
    /**
     * Handle successful payment redirect
     *
     * User is redirected here after successful payment on CHIP
     * Verifies the payment and activates subscription
     */
    public function success(Request $request)
    {
        Log::info('Payment redirect - Success', [
            'user_id' => auth()->id(),
            'params' => $request->all(),
        ]);

        // Get purchase ID from CHIP redirect
        $purchaseId = $request->query('id') ?? $request->query('purchase_id');

        if ($purchaseId) {
            try {
                // Verify payment with CHIP API
                $activated = $this->verifyAndProcessPayment($purchaseId, $request->user()->id);

                return redirect()
                    ->route('dashboard')
                    ->with($activated ? 'success' : 'warning', $activated
                        ? 'Payment successful! Your subscription is now active.'
                        : 'Your payment is still being verified.');
            } catch (\Exception $e) {
                Log::error('Payment verification failed on redirect', [
                    'purchase_id' => $purchaseId,
                    'error' => $e->getMessage(),
                ]);

                return redirect()
                    ->route('dashboard')
                    ->with('warning', 'Payment received. We are verifying your payment and will activate your subscription shortly.');
            }
        }

        return redirect()
            ->route('dashboard')
            ->with('warning', 'Your payment is still being verified.');
    }

    /**
     * Verify payment with CHIP and process subscription
     */
    protected function verifyAndProcessPayment(string $purchaseId, int $userId): bool
    {
        $transaction = Transaction::where('transaction_id', $purchaseId)
            ->where('gateway', 'chip')->where('user_id', $userId)->firstOrFail();

        // Get CHIP gateway configuration
        $gateway = PaymentGateway::where('code', 'chip')->firstOrFail();
        $verified = (new \App\Services\Payment\ChipGateway($gateway))->verifyPurchase($purchaseId);

        app(SubscriptionPaymentService::class)->process(
            $transaction, $verified->status, (string) $verified->amount,
            $verified->currency, $verified->metadata ?? []
        );

        return $verified->status === 'success';
    }

    /**
     * Handle failed payment redirect
     *
     * User is redirected here after failed/cancelled payment on CHIP
     * Shows an error message and suggests retry
     */
    public function failed(Request $request)
    {
        Log::info('Payment redirect - Failed', [
            'user_id' => auth()->id(),
            'params' => $request->all(),
        ]);

        $purchaseId = $request->query('id') ?? $request->query('purchase_id');

        if ($purchaseId) {
            Log::info('Failed payment redirect with purchase ID', [
                'purchase_id' => $purchaseId,
                'user_id' => auth()->id(),
            ]);
        }

        $payment = $purchaseId ? Transaction::where('transaction_id', $purchaseId)
            ->where('gateway', 'chip')->where('user_id', $request->user()->id)->first() : null;

        return redirect()
            ->route($payment ? 'checkout.index' : 'profile.edit', $payment ? [
                'plan_id' => $payment->plan_id,
                'cycle' => $payment->metadata['billing_cycle'] ?? 'monthly',
            ] : [])
            ->with('error', 'Payment failed or was cancelled. Please try again.');
    }
}
