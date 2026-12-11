<?php

namespace App\Contracts;

use App\Models\EInvoiceDocument;

/**
 * LHDN MyInvois API. Bound in AppServiceProvider; today only the mock exists, so
 * submission is disabled unless config('features.einvoice_submission') is on.
 */
interface MyInvoisGateway
{
    public function submitDocument(EInvoiceDocument $document): array;

    public function checkStatus(string $uuid): array;

    public function cancelDocument(string $uuid, string $reason): array;

    public function getDocument(string $uuid): array;

    public function isConfigured(): bool;
}
