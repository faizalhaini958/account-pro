<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Models\TenantPaymentAccount;
use App\Services\Payments\Chip\ChipClient;
use App\Services\Payments\Chip\ChipException;
use App\Services\Payments\Chip\PurchasePaidHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * G4-04: CHIP's success_callback for a company's own account: POST /webhooks/chip/{account uuid}.
 *
 * 1. The account comes from the uuid in the URL (never a tenant id). Unknown → 404.
 *    A *disconnected* account is still processed: a customer may have paid on a checkout opened
 *    before the disconnect, and that money must reach review, not vanish (DG-4).
 * 2. The X-Signature must verify against the account's stored CHIP public key. No key, no or bad
 *    signature → 401. Never skipped (unlike the platform's subscription callback).
 * 3. The purchase is re-fetched with the account's key; only that data is trusted, and it must
 *    belong to the account's brand.
 * 4. PurchasePaidHandler records the receipt or holds the payment for review.
 *
 * 200 once handled (CHIP stops retrying); 503 when CHIP or the database is briefly unavailable.
 */
class ChipWebhookController extends Controller
{
    public function __construct(private readonly PurchasePaidHandler $handler) {}

    public function __invoke(Request $request, string $account): JsonResponse
    {
        $paymentAccount = TenantPaymentAccount::withoutGlobalScope('tenant')
            ->with('tenant')
            ->where('uuid', $account)
            ->where('provider', TenantPaymentAccount::PROVIDER_CHIP)
            ->first();

        if (! $paymentAccount || ! $paymentAccount->tenant?->is_active) {
            return response()->json(['error' => 'not found'], 404);
        }

        $raw = $request->getContent();
        if (! $paymentAccount->public_key || ! ChipClient::verifySignature($raw, $request->header(ChipClient::SIGNATURE_HEADER), $paymentAccount->public_key)) {
            Log::warning('CHIP webhook: signature rejected', ['account' => $paymentAccount->uuid, 'ip' => $request->ip()]);

            return response()->json(['error' => 'invalid signature'], 401);
        }

        \App\Support\OnlinePaymentsHealth::webhookReceived();

        $id = json_decode($raw, true)['id'] ?? null;
        if (! is_string($id) || $id === '') {
            return response()->json(['error' => 'missing purchase id'], 400);
        }

        try {
            $purchase = ChipClient::fromAccount($paymentAccount)->getPurchase($id);
        } catch (ChipException $e) {
            // CHIP unreachable / 5xx: let CHIP retry. A purchase CHIP doesn't know: nothing to do.
            $temporary = $e->getCode() === 0 || $e->getCode() >= 500;
            Log::warning('CHIP webhook: purchase re-fetch failed', ['account' => $paymentAccount->uuid, 'purchase_id' => $id, 'error' => $e->getMessage()]);

            return response()->json(['error' => 'purchase lookup failed'], $temporary ? 503 : 200);
        }

        if (($purchase['brand_id'] ?? null) !== $paymentAccount->brand_id) {
            Log::warning('CHIP webhook: purchase belongs to another brand', ['account' => $paymentAccount->uuid, 'purchase_id' => $id]);

            return response()->json(['error' => 'brand mismatch'], 403);
        }

        try {
            $result = $this->handler->handle($paymentAccount, $purchase);
        } catch (\Illuminate\Database\QueryException $e) {
            report($e);

            return response()->json(['error' => 'temporarily unavailable'], 503);
        }

        return response()->json(['result' => $result]);
    }
}
