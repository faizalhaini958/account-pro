<?php

namespace App\Services\Posting\Rules;

use App\Models\SupplierPayment;
use App\Services\Posting\Contracts\PostingRuleInterface;
use App\Services\Posting\GLAccountResolver;
use Illuminate\Database\Eloquent\Model;

class PaymentPostingRule implements PostingRuleInterface
{
    protected GLAccountResolver $glResolver;

    public function __construct(GLAccountResolver $glResolver)
    {
        $this->glResolver = $glResolver;
    }

    public function getJournalLines(Model $transaction): array
    {
        /** @var SupplierPayment $transaction */
        $lines = [];

        // Dr: Accounts Payable
        $apAccountId = $this->glResolver->getAccountId('ap_account');

        $lines[] = [
            'account_id' => $apAccountId,
            'debit' => $transaction->amount,
            'credit' => 0,
            'description' => 'Payment to ' . $transaction->supplier->name,
        ];

        // Cr: Bank/Cash Account
        // Same link the receipt rule uses: bank_accounts.account_id -> chart_of_accounts.
        $bankAccountId = $transaction->bankAccount?->account_id;
        if (! $bankAccountId) {
            throw new \App\Exceptions\DocumentStateException('Pilih akaun bank yang dipautkan ke carta akaun. (Select a bank account linked to the chart of accounts.)');
        }

        $lines[] = [
            'account_id' => $bankAccountId,
            'debit' => 0,
            'credit' => $transaction->amount,
            'description' => 'Payment made to ' . $transaction->supplier->name,
        ];

        return $lines;
    }

    public function getDescription(Model $transaction): string
    {
        /** @var SupplierPayment $transaction */
        return "Payment {$transaction->number} to {$transaction->supplier->name}";
    }

    public function getReference(Model $transaction): string
    {
        /** @var SupplierPayment $transaction */
        return $transaction->number;
    }
}
