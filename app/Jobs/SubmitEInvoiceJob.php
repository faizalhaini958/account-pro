<?php

namespace App\Jobs;

use App\Contracts\MyInvoisGateway;
use App\Exceptions\MyInvoisValidationException;
use App\Models\EInvoiceDocument;
use App\Models\Tenant;
use App\Notifications\EInvoiceSubmissionFailedNotification;
use App\Services\SubscriptionLimitService;
use App\Services\TenantContext;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Submits one e-invoice to MyInvois (P3-12).
 *
 * - Runs as the document's company (a queue worker has no signed-in user).
 * - Only an LHDN validation response (MyInvoisValidationException, or success=false) marks the
 *   document `rejected`. Network and server errors are rethrown, so the queue retries with
 *   back-off; after the last try, failed() tells the company owner and the document stays
 *   `prepared`.
 * - Unique per document, and re-checks the status before sending, so it is never filed twice.
 */
class SubmitEInvoiceJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var array<int, int> seconds between tries */
    public array $backoff = [60, 300, 900, 3600];

    public int $uniqueFor = 7200;

    public function __construct(public EInvoiceDocument $document)
    {
    }

    public function uniqueId(): string
    {
        return (string) $this->document->id;
    }

    public function handle(MyInvoisGateway $gateway): void
    {
        // Submission is off until a real MyInvois client exists; never fake a filing.
        if (! config('features.einvoice_submission')) {
            Log::warning("E-invoice submission is disabled; document {$this->document->id} was not submitted.");

            return;
        }

        $tenant = Tenant::find($this->document->tenant_id);
        if (!$tenant) {
            return;
        }

        TenantContext::run($tenant, function () use ($gateway) {
            // Another worker or a user may have moved it on since this job was queued.
            $document = EInvoiceDocument::find($this->document->id);
            if (!$document || $document->status !== 'prepared') {
                return;
            }

            try {
                $result = $gateway->submitDocument($document);
            } catch (MyInvoisValidationException $e) {
                $this->reject($document, $e->getMessage());

                return;
            }
            // Any other exception propagates: the queue retries.

            if (!($result['success'] ?? false)) {
                $this->reject($document, $result['message'] ?? 'Submission rejected');

                return;
            }

            CheckEInvoiceStatusJob::dispatch($document)->delay(now()->addMinutes(2));
        });
    }

    public function failed(?Throwable $exception): void
    {
        $reason = $exception?->getMessage() ?: 'Unknown error';

        Log::error('E-invoice submission failed after retries', [
            'document_id' => $this->document->id,
            'tenant_id' => $this->document->tenant_id,
            'error' => $reason,
        ]);

        $tenant = Tenant::find($this->document->tenant_id);
        $owner = $tenant ? app(SubscriptionLimitService::class)->getTenantOwner($tenant) : null;

        $owner?->notify(new EInvoiceSubmissionFailedNotification($this->document, $reason));
    }

    private function reject(EInvoiceDocument $document, string $message): void
    {
        $document->update(['status' => 'rejected', 'validation_errors' => $message]);
    }
}
