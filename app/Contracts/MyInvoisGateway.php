<?php

namespace App\Contracts;

use App\Models\EInvoiceDocument;

/**
 * LHDN MyInvois API. Bound in AppServiceProvider; today only the mock exists, so
 * submission is disabled unless config('features.einvoice_submission') is on.
 *
 * Error contract (P3-12), which the queue jobs rely on:
 *  - LHDN rejected the document (validation): throw App\Exceptions\MyInvoisValidationException
 *    (or return ['success' => false, 'message' => ...]). The document becomes `rejected`.
 *  - Network error, timeout, 401/429/5xx: throw any other exception. The job retries with back-off.
 *  - Read the company's credentials from the document's tenant / TenantContext at call time, not in
 *    the constructor (jobs set the company just before calling).
 */
interface MyInvoisGateway
{
    public function submitDocument(EInvoiceDocument $document): array;

    public function checkStatus(string $uuid): array;

    public function cancelDocument(string $uuid, string $reason): array;

    public function getDocument(string $uuid): array;

    public function isConfigured(): bool;
}
