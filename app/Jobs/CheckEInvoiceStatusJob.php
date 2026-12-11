<?php

namespace App\Jobs;

use App\Contracts\MyInvoisGateway;
use App\Models\EInvoiceDocument;
use App\Models\Tenant;
use App\Services\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Polls MyInvois until a submitted document is validated or rejected (P3-12). While LHDN is still
 * processing, the job puts itself back on the queue; it gives up after about a day — the user can
 * still press "check status".
 */
class CheckEInvoiceStatusJob implements ShouldQueue
{
    use Queueable;

    /** Polls: every 5 min for an hour, then hourly (see backoff()). */
    public int $tries = 30;

    private const FINAL_STATUSES = ['validated', 'rejected', 'cancelled'];

    /** LHDN status names → ours. */
    private const STATUS_MAP = ['valid' => 'validated', 'validated' => 'validated', 'invalid' => 'rejected', 'rejected' => 'rejected', 'cancelled' => 'cancelled'];

    public function __construct(public EInvoiceDocument $document)
    {
    }

    public function handle(MyInvoisGateway $gateway): void
    {
        if (! config('features.einvoice_submission')) {
            return;
        }

        $tenant = Tenant::find($this->document->tenant_id);
        if (!$tenant) {
            return;
        }

        TenantContext::run($tenant, function () use ($gateway) {
            $document = EInvoiceDocument::find($this->document->id);
            if (!$document || !$document->uuid || $document->status !== 'submitted') {
                return;
            }

            $result = $gateway->checkStatus($document->uuid); // network errors: rethrown → retried
            $status = self::STATUS_MAP[strtolower((string) ($result['status'] ?? ''))] ?? null;

            if ($status === null) {
                // Still processing at LHDN.
                $this->release($this->attempts() < 12 ? 300 : 3600);

                return;
            }

            $document->refresh();
            if (!in_array($document->status, self::FINAL_STATUSES, true)) {
                $document->update(array_filter([
                    'status' => $status,
                    'validated_at' => $status === 'validated' ? now() : null,
                    'validation_errors' => $status === 'rejected' ? json_encode($result['errors'] ?? $result['message'] ?? 'Invalid') : null,
                ], fn ($v) => $v !== null));
            }
        });
    }
}
