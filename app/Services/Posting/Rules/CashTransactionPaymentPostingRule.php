<?php

namespace App\Services\Posting\Rules;

use App\Models\CashTransactionPayment;
use App\Services\Posting\Contracts\PostingRuleInterface;
use App\Services\Posting\GLAccountResolver;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * A payment collected against a credit cash receipt (hutang):
 * Dr Cash in Hand / Bank, Cr Accounts Receivable.
 */
class CashTransactionPaymentPostingRule implements PostingRuleInterface
{
    public function __construct(private GLAccountResolver $accounts) {}

    public function getJournalLines(Model $payment): array
    {
        /** @var CashTransactionPayment $payment */
        $moneyAccountId = $payment->bankAccount?->account_id
            ?? ($payment->payment_method === 'cash' ? $this->accounts->getAccount('1101')?->id : null);

        if (! $moneyAccountId) {
            throw new RuntimeException('Select a bank account linked to the chart of accounts, or configure Cash in Hand (1101).');
        }

        return [
            ['account_id' => $moneyAccountId, 'debit' => $payment->amount, 'credit' => 0],
            ['account_id' => $this->accounts->getAccountId('ar_account'), 'debit' => 0, 'credit' => $payment->amount],
        ];
    }

    public function getDescription(Model $payment): string
    {
        /** @var CashTransactionPayment $payment */
        $sale = $payment->cashTransaction;
        $customer = $sale?->customer?->name;

        return 'Credit payment for '.$sale?->number.($customer ? ' from '.$customer : '');
    }

    public function getReference(Model $payment): string
    {
        /** @var CashTransactionPayment $payment */
        return (string) $payment->cashTransaction?->number;
    }
}
