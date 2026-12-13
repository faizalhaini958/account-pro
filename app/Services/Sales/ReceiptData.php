<?php

namespace App\Services\Sales;

use Illuminate\Http\UploadedFile;

/**
 * G0-02: everything needed to record a customer receipt, whoever records it (the receipt form,
 * the invoice "Record payment" page, or later the CHIP webhook in G4-04).
 */
final class ReceiptData
{
    public const SOURCE_MANUAL = 'manual';

    public const SOURCE_CHIP = 'chip';

    /**
     * @param  array<int, array{invoice_id: int|string, amount: int|float|string}>  $allocations
     */
    public function __construct(
        public readonly int $customerId,
        public readonly int $bankAccountId,
        public readonly string $date,
        public readonly string $paymentMethod,
        public readonly int|float|string $amount,
        public readonly array $allocations = [],
        public readonly ?string $referenceNumber = null,
        public readonly ?string $notes = null,
        public readonly ?UploadedFile $evidence = null,
        public readonly string $source = self::SOURCE_MANUAL,
    ) {}

    /** From the validated receipt form. */
    public static function fromValidated(array $validated, ?UploadedFile $evidence = null): self
    {
        return new self(
            customerId: (int) $validated['customer_id'],
            bankAccountId: (int) $validated['bank_account_id'],
            date: $validated['date'],
            paymentMethod: $validated['payment_method'],
            amount: $validated['amount'],
            allocations: $validated['allocations'] ?? [],
            referenceNumber: $validated['reference_number'] ?? null,
            notes: $validated['notes'] ?? null,
            evidence: $evidence,
        );
    }
}
