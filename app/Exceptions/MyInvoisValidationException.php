<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * LHDN looked at the document and rejected it (schema / business-rule errors). Final: retrying the
 * same document cannot succeed, so the job marks it `rejected`.
 *
 * Gateways throw any OTHER exception for network errors, timeouts and 5xx responses; the queue
 * then retries with back-off (P3-12).
 */
class MyInvoisValidationException extends RuntimeException
{
    /**
     * @param  array<int|string, mixed>  $errors
     */
    public function __construct(string $message, public readonly array $errors = [])
    {
        parent::__construct($message);
    }
}
