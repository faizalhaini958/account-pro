<?php

namespace App\Services\Posting\Rules;

use App\Models\CashTransaction;
use App\Services\Posting\Contracts\PostingRuleInterface;
use App\Services\Posting\GLAccountResolver;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

class CashTransactionPostingRule implements PostingRuleInterface
{
    public function __construct(private GLAccountResolver $accounts)
    {
    }

    public function getJournalLines(Model $transaction): array
    {
        /** @var CashTransaction $transaction */
        $paymentAccountId = $transaction->payment_method === 'cash'
            ? $this->accounts->getAccount('1101')?->id
            : $transaction->bankAccount?->account_id;

        if (!$paymentAccountId) {
            throw new RuntimeException('Select a bank account linked to the chart of accounts, or configure Cash in Hand (1101).');
        }

        if ($transaction->isCashSale()) {
            $salesAccountId = $this->accounts->getAccountId('sales_account', '4100');
            if (!$salesAccountId) {
                throw new RuntimeException('Configure a Sales Revenue account before posting this cash sale.');
            }

            $lines = [
                ['account_id' => $paymentAccountId, 'debit' => $transaction->total, 'credit' => 0],
                ['account_id' => $salesAccountId, 'debit' => 0, 'credit' => $transaction->amount],
            ];

            if ($transaction->tax_amount > 0) {
                $taxAccountId = $this->accounts->getAccountId('tax_payable', '2110');
                if (!$taxAccountId) {
                    throw new RuntimeException('Configure a tax payable account before posting a taxed cash sale.');
                }
                $lines[] = ['account_id' => $taxAccountId, 'debit' => 0, 'credit' => $transaction->tax_amount];
            }

            return $lines;
        }

        $expenseAccountId = $transaction->expenseCategory?->account_id;
        if (!$expenseAccountId) {
            throw new RuntimeException('Select an expense category linked to a GL account before posting.');
        }

        // Cash expenses are posted gross; no input tax claim is inferred from this form.
        return [
            ['account_id' => $expenseAccountId, 'debit' => $transaction->total, 'credit' => 0],
            ['account_id' => $paymentAccountId, 'debit' => 0, 'credit' => $transaction->total],
        ];
    }

    public function getDescription(Model $transaction): string
    {
        return ($transaction->isCashSale() ? 'Cash sale ' : 'Cash expense ') . $transaction->number . ' - ' . $transaction->description;
    }

    public function getReference(Model $transaction): string
    {
        return $transaction->number;
    }
}
