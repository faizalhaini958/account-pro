<?php

namespace App\Support;

use App\Models\PaymentRequest;
use App\Models\TenantPaymentAccount;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * G4-05: what the platform admin sees about online payments across all companies: payments held
 * for review (DG-4), purchases still open, when CHIP last called back and when the sweeper last ran.
 */
class OnlinePaymentsHealth
{
    public const LAST_WEBHOOK_KEY = 'chip:last_webhook_at';

    public const LAST_SWEEP_KEY = 'chip:last_sweep_at';

    /** A verified callback arrived (signature checked). */
    public static function webhookReceived(): void
    {
        Cache::forever(self::LAST_WEBHOOK_KEY, now()->toIso8601String());
    }

    public static function swept(): void
    {
        Cache::forever(self::LAST_SWEEP_KEY, now()->toIso8601String());
    }

    /**
     * @return array{enabled: bool, connected_accounts: int, needs_review: int, open_requests: int,
     *               last_webhook_at: ?string, last_sweep_at: ?string}
     */
    public static function summary(): array
    {
        $at = fn (string $key) => ($v = Cache::get($key)) ? Carbon::parse($v)->toIso8601String() : null;

        return [
            'enabled' => (bool) config('features.online_payments'),
            'connected_accounts' => TenantPaymentAccount::withoutGlobalScope('tenant')->where('status', TenantPaymentAccount::STATUS_ACTIVE)->count(),
            'needs_review' => PaymentRequest::withoutGlobalScope('tenant')->where('status', PaymentRequest::STATUS_NEEDS_REVIEW)->count(),
            'open_requests' => PaymentRequest::withoutGlobalScope('tenant')->where('status', PaymentRequest::STATUS_CREATED)->count(),
            'last_webhook_at' => $at(self::LAST_WEBHOOK_KEY),
            'last_sweep_at' => $at(self::LAST_SWEEP_KEY),
        ];
    }
}
