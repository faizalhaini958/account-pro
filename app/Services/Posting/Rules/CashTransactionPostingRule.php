<?php

namespace App\Services\Posting\Rules;

use App\Models\CashTransaction;
use App\Services\Posting\Contracts\PostingRuleInterface;
use App\Services\Posting\GLAccountResolver;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

class CashTransactionPostingRule implements PostingRuleInterface
{
    public function __construct(private GLAccountResolver $accounts) {}

    /** @var list<array{cogs_account_id: int|null, inventory_account_id: int|null, amount: float}> */
    private array $costOfSales = [];

    /** Cost of the stock sold (FIFO), added as Dr COGS / Cr Inventory on a cash sale. */
    public function withCostOfSales(array $costOfSales): static
    {
        $this->costOfSales = $costOfSales;

        return $this;
    }

    public function getJournalLines(Model $transaction): array
    {
        /** @var CashTransaction $transaction */
        // A credit sale (hutang) is owed by the customer: it goes to Accounts Receivable and
        // is cleared by the payments collected later (CashTransactionPaymentPostingRule).
        // Otherwise the To/From Account: a chosen bank account wins (cash may be banked straight
        // away); a cash transaction without one goes through Cash in Hand (1101).
        $paymentAccountId = $transaction->isCredit() && $transaction->isCashSale()
            ? $this->accounts->getAccountId('ar_account')
            : ($transaction->bankAccount?->account_id
                ?? ($transaction->payment_method === 'cash' ? $this->accounts->getAccount('1101')?->id : null));

        if (! $paymentAccountId) {
            throw new RuntimeException('Select a bank account linked to the chart of accounts, or configure Cash in Hand (1101).');
        }

        if ($transaction->isCashSale()) {
            $salesAccountId = $this->accounts->getAccountId('sales_account');

            $lines = [
                ['account_id' => $paymentAccountId, 'debit' => $transaction->total, 'credit' => 0],
                ['account_id' => $salesAccountId, 'debit' => 0, 'credit' => $transaction->amount],
            ];

            if ($transaction->tax_amount > 0) {
                $taxAccountId = $this->accounts->getAccountId('tax_payable');
                $lines[] = ['account_id' => $taxAccountId, 'debit' => 0, 'credit' => $transaction->tax_amount];
            }

            foreach ($this->costOfSales as $row) {
                $amount = round((float) $row['amount'], 2);
                if ($amount <= 0) {
                    continue;
                }
                $lines[] = ['account_id' => $row['cogs_account_id'] ?: $this->accounts->getAccountId('cogs_account'), 'debit' => $amount, 'credit' => 0, 'description' => 'Cost of goods sold'];
                $lines[] = ['account_id' => $row['inventory_account_id'] ?: $this->accounts->getAccountId('inventory'), 'debit' => 0, 'credit' => $amount, 'description' => 'Inventory sold'];
            }

            return $lines;
        }

        $expenseAccountId = $transaction->expenseCategory?->account_id;
        if (! $expenseAccountId) {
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
        return ($transaction->isCashSale() ? 'Cash sale ' : 'Cash expense ').$transaction->number.' - '.$transaction->description;
    }

    public function getReference(Model $transaction): string
    {
        return $transaction->number;
    }
}
