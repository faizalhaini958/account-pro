<?php

namespace App\Services\Posting\Rules;

use App\Exceptions\DocumentStateException;
use App\Models\Expense;
use App\Services\Posting\Contracts\PostingRuleInterface;
use App\Services\Posting\GLAccountResolver;
use Illuminate\Database\Eloquent\Model;

/**
 * P2-11: an expense paid from a bank account or in cash.
 *
 *   Dr  expense category's GL account   amount (gross: SST on expenses is not claimable, D2)
 *   Cr  bank account's linked GL account, or Cash in Hand (1101) when paid in cash
 *
 * Expenses have no "unpaid / on credit" state, so there is no AP branch: bills on
 * credit are entered as purchase invoices.
 */
class ExpensePostingRule implements PostingRuleInterface
{
    public function __construct(private GLAccountResolver $accounts) {}

    public function getJournalLines(Model $transaction): array
    {
        /** @var Expense $transaction */
        $expenseAccountId = $transaction->category?->account_id;
        if (! $expenseAccountId) {
            throw new DocumentStateException(
                'Kategori perbelanjaan ini belum dipautkan ke akaun GL. Sila tetapkan akaun di Kategori Perbelanjaan. '
                .'(This expense category is not linked to a GL account. Set one under Expense Categories.)'
            );
        }

        $paymentAccountId = $this->paymentAccountId($transaction);
        $amount = $transaction->amount;

        return [
            ['account_id' => $expenseAccountId, 'debit' => $amount, 'credit' => 0],
            ['account_id' => $paymentAccountId, 'debit' => 0, 'credit' => $amount],
        ];
    }

    public function getDescription(Model $transaction): string
    {
        return 'Expense '.$transaction->number.' - '.$transaction->description;
    }

    public function getReference(Model $transaction): string
    {
        return $transaction->number;
    }

    /** True when the payment method is cash, whatever its spelling ("cash", "Cash"). */
    public static function isCash(?string $paymentMethod): bool
    {
        return strtolower(trim((string) $paymentMethod)) === 'cash';
    }

    private function paymentAccountId(Expense $expense): int
    {
        if ($expense->bank_account_id) {
            $accountId = $expense->bankAccount?->account_id;
            if (! $accountId) {
                throw new DocumentStateException(
                    'Akaun bank yang dipilih belum dipautkan ke akaun GL. Sila pautkan di Akaun Bank. '
                    .'(The selected bank account is not linked to a GL account. Link it under Bank Accounts.)'
                );
            }

            return $accountId;
        }

        if (self::isCash($expense->payment_method)) {
            return $this->accounts->getAccount('1101')?->id ?? throw new DocumentStateException(
                'Akaun Tunai di Tangan (1101) tidak dijumpai dalam carta akaun. '
                .'(Cash in Hand account 1101 was not found in the chart of accounts.)'
            );
        }

        throw new DocumentStateException(
            'Sila pilih akaun bank untuk bayaran ini, atau pilih kaedah bayaran Tunai. '
            .'(Select the bank account this expense was paid from, or choose the Cash payment method.)'
        );
    }
}
