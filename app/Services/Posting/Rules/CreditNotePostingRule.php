<?php

namespace App\Services\Posting\Rules;

use App\Exceptions\MissingGlAccountException;
use App\Models\CreditNote;
use App\Services\Posting\Contracts\PostingRuleInterface;
use App\Services\Posting\GLAccountResolver;
use Illuminate\Database\Eloquent\Model;

/**
 * P2-06 / D5: a credit note reverses revenue and SST and reduces what the customer owes.
 *
 *   Dr Sales Returns & Allowances (falls back to Sales)   net of discount
 *   Dr SST Payable                                         tax
 *   Cr Accounts Receivable                                 total
 */
class CreditNotePostingRule implements PostingRuleInterface
{
    public function __construct(private GLAccountResolver $glResolver) {}

    public function getJournalLines(Model $transaction): array
    {
        /** @var CreditNote $transaction */
        $net = round((float) $transaction->subtotal - (float) $transaction->discount_amount, 2);
        $tax = round((float) $transaction->tax_amount, 2);
        $customer = $transaction->customer?->name;

        try {
            $returnsAccountId = $this->glResolver->getAccountId('sales_returns_account');
        } catch (MissingGlAccountException) {
            $returnsAccountId = $this->glResolver->getAccountId('sales_account');
        }

        $lines = [[
            'account_id' => $returnsAccountId,
            'debit' => $net,
            'credit' => 0,
            'description' => 'Sales returns - '.$customer,
        ]];

        if ($tax > 0) {
            $lines[] = [
                'account_id' => $this->glResolver->getAccountId('tax_payable'),
                'debit' => $tax,
                'credit' => 0,
                'description' => 'SST reversed',
            ];
        }

        $lines[] = [
            'account_id' => $this->glResolver->getAccountId('ar_account'),
            'debit' => 0,
            'credit' => round($net + $tax, 2),
            'description' => 'Accounts Receivable - '.$customer,
        ];

        return $lines;
    }

    public function getDescription(Model $transaction): string
    {
        return "Credit Note {$transaction->number} - {$transaction->customer?->name}";
    }

    public function getReference(Model $transaction): string
    {
        return $transaction->number;
    }
}
