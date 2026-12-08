<?php

namespace App\Http\Controllers\Subscription;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

use App\Models\PaymentGateway;
use App\Models\Transaction;
use App\Services\SubscriptionPaymentService;
use Illuminate\Support\Facades\Log;

class PaymentCallbackController extends Controller
{
    public function handle(Request $request, string $gateway)
    {
        try {
            abort_unless($gateway === 'chip', 404);
            $gatewayModel = PaymentGateway::where('code', $gateway)->firstOrFail();
            
            $gatewayService = new \App\Services\Payment\ChipGateway($gatewayModel);
            
            // Verify and get transaction details from gateway
            $transactionData = $gatewayService->handleCallback($request);
            
            // Find local transaction
            // Note: ChipGateway handleCallback returns a new Transaction object or helps find one. 
            // Better to find by transaction_id
            $transaction = Transaction::where('transaction_id', $transactionData->transaction_id)
                ->where('gateway', $gateway)
                ->first();

            if (!$transaction) {
                 Log::error("Transaction not found for ID: {$transactionData->transaction_id}");
                 return response()->json(['error' => 'Transaction record not found.'], 404);
            }

            app(SubscriptionPaymentService::class)->process(
                $transaction, $transactionData->status, (string) $transactionData->amount,
                $transactionData->currency, $transactionData->metadata ?? []
            );

            return response()->json(['received' => true]);

        } catch (\Exception $e) {
            Log::error('Payment Callback Error: ' . $e->getMessage());
            return response()->json(['error' => 'Payment verification failed.'], 422);
        }
    }

}
