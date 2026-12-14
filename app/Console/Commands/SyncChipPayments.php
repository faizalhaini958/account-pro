<?php

namespace App\Console\Commands;

use App\Models\PaymentRequest;
use App\Services\Payments\Chip\ChipClient;
use App\Services\Payments\Chip\ChipException;
use App\Services\Payments\Chip\PurchasePaidHandler;
use App\Support\OnlinePaymentsHealth;
use Illuminate\Console\Command;

/**
 * G4-05: catches payments whose CHIP callback never arrived, and expires old purchases.
 *
 * Every 10 minutes, for each `created` request between 15 minutes and 3 days old, asks CHIP for the
 * purchase with the company's own key:
 * - paid      → PurchasePaidHandler, exactly as the webhook (locked and idempotent: if the webhook
 *               arrives later, or already did, there is still one receipt);
 * - expired   → expired; cancelled → cancelled; error → failed;
 * - otherwise → expired once our 24 h expiry has passed, else left alone.
 * Older `created` requests past their expiry are expired without asking CHIP.
 * A disconnected account is still asked: a late payment must reach review (DG-4).
 */
class SyncChipPayments extends Command
{
    protected $signature = 'payments:sync-chip {--dry-run : Report, change nothing}';

    protected $description = 'Record CHIP payments whose callback was missed, and expire old purchases';

    public const MIN_AGE_MINUTES = 15;

    public const MAX_AGE_DAYS = 3;

    public function handle(PurchasePaidHandler $handler): int
    {
        $counts = ['checked' => 0, 'recorded' => 0, 'needs_review' => 0, 'expired' => 0, 'cancelled' => 0, 'failed' => 0, 'errors' => 0];
        $dry = (bool) $this->option('dry-run');

        PaymentRequest::withoutGlobalScope('tenant')
            ->with('paymentAccount.tenant')
            ->where('status', PaymentRequest::STATUS_CREATED)
            ->where('created_at', '<=', now()->subMinutes(self::MIN_AGE_MINUTES))
            ->orderBy('id')
            ->chunkById(100, function ($requests) use ($handler, $dry, &$counts) {
                foreach ($requests as $request) {
                    $this->sweep($request, $handler, $dry, $counts);
                }
            });

        if (! $dry) {
            OnlinePaymentsHealth::swept();
        }

        $this->info(collect($counts)->map(fn ($n, $k) => "{$k}: {$n}")->implode(', '));

        return self::SUCCESS;
    }

    private function sweep(PaymentRequest $request, PurchasePaidHandler $handler, bool $dry, array &$counts): void
    {
        $account = $request->paymentAccount;
        if (! $account || ! $account->tenant?->is_active) {
            return;
        }

        if ($request->created_at->lt(now()->subDays(self::MAX_AGE_DAYS))) {
            if ($request->expires_at->isPast()) {
                $this->setStatus($request, PaymentRequest::STATUS_EXPIRED, $dry, $counts);
            }

            return;
        }

        $counts['checked']++;
        try {
            $purchase = ChipClient::fromAccount($account)->getPurchase($request->provider_purchase_id);
        } catch (ChipException $e) {
            $counts['errors']++;
            $this->warn("#{$request->id} {$request->provider_purchase_id}: {$e->getMessage()}");

            return;
        }

        if (($purchase['brand_id'] ?? null) !== $account->brand_id) {
            $counts['errors']++;
            $this->warn("#{$request->id} {$request->provider_purchase_id}: belongs to another brand");

            return;
        }

        match ($purchase['status'] ?? null) {
            'paid' => $dry ? $counts['recorded']++ : $this->settle($handler, $account, $purchase, $counts),
            'expired' => $this->setStatus($request, PaymentRequest::STATUS_EXPIRED, $dry, $counts),
            'cancelled' => $this->setStatus($request, PaymentRequest::STATUS_CANCELLED, $dry, $counts),
            'error' => $this->setStatus($request, PaymentRequest::STATUS_FAILED, $dry, $counts),
            default => $request->expires_at->isPast() ? $this->setStatus($request, PaymentRequest::STATUS_EXPIRED, $dry, $counts) : null,
        };
    }

    private function settle(PurchasePaidHandler $handler, $account, array $purchase, array &$counts): void
    {
        $result = $handler->handle($account, $purchase);
        if ($result === PurchasePaidHandler::RECORDED) {
            $counts['recorded']++;
        } elseif ($result === PurchasePaidHandler::NEEDS_REVIEW) {
            $counts['needs_review']++;
        }
    }

    /** Only from `created`: never overwrite what the webhook just did. */
    private function setStatus(PaymentRequest $request, string $status, bool $dry, array &$counts): void
    {
        $key = $status === PaymentRequest::STATUS_FAILED ? 'failed' : $status;
        if ($dry) {
            $counts[$key]++;

            return;
        }

        $changed = PaymentRequest::withoutGlobalScope('tenant')
            ->whereKey($request->id)
            ->where('status', PaymentRequest::STATUS_CREATED)
            ->update(['status' => $status]);
        $counts[$key] += $changed;
    }
}
