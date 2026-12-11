<?php

namespace App\Services\Posting\Rules;

use App\Models\Invoice;
use App\Services\Posting\Contracts\PostingRuleInterface;
use App\Services\Posting\GLAccountResolver;
use Illuminate\Database\Eloquent\Model;

class SalesInvoicePostingRule implements PostingRuleInterface
{
    protected GLAccountResolver $glResolver;

    /** @var list<array{cogs_account_id: int|null, inventory_account_id: int|null, amount: float}> */
    protected array $costOfSales = [];

    public function __construct(GLAccountResolver $glResolver)
    {
        $this->glResolver = $glResolver;
    }

    /**
     * Cost of the stock sold, from the FIFO stock-out (P2-12). Adds Dr COGS / Cr Inventory.
     * Per-product accounts win; null falls back to the tenant's cogs_account / inventory roles.
     *
     * @param  list<array{cogs_account_id: int|null, inventory_account_id: int|null, amount: float}>  $costOfSales
     */
    public function withCostOfSales(array $costOfSales): static
    {
        $this->costOfSales = $costOfSales;

        return $this;
    }

    public function getJournalLines(Model $transaction): array
    {
        /** @var Invoice $transaction */
        $lines = [];

        // Dr: Accounts Receivable
        $arAccountId = $this->glResolver->getAccountId('ar_account');

        $lines[] = [
            'account_id' => $arAccountId,
            'debit' => $transaction->total,
            'credit' => 0,
            'description' => 'Accounts Receivable - ' . $transaction->customer->name,
        ];

        // Cr: Sales Revenue
        $salesAccountId = $this->glResolver->getAccountId('sales_account');

        $lines[] = [
            'account_id' => $salesAccountId,
            'debit' => 0,
            'credit' => $transaction->subtotal,
            'description' => 'Sales Revenue',
        ];

        // Cr: Tax Payable (if applicable)
        if ($transaction->tax_amount > 0) {
            $taxAccountId = $this->glResolver->getAccountId('tax_payable');

            $lines[] = [
                'account_id' => $taxAccountId,
                'debit' => 0,
                'credit' => $transaction->tax_amount,
                'description' => 'SST Payable',
            ];
        }

        $cogs = [];
        foreach ($this->costOfSales as $row) {
            if (round($row['amount'], 2) <= 0) {
                continue;
            }
            $cogsId = $row['cogs_account_id'] ?: $this->glResolver->getAccountId('cogs_account');
            $inventoryId = $row['inventory_account_id'] ?: $this->glResolver->getAccountId('inventory');
            $cogs["{$cogsId}:{$inventoryId}"] ??= [$cogsId, $inventoryId, 0.0];
            $cogs["{$cogsId}:{$inventoryId}"][2] += $row['amount'];
        }
        foreach ($cogs as [$cogsId, $inventoryId, $amount]) {
            $amount = round($amount, 2);
            $lines[] = ['account_id' => $cogsId, 'debit' => $amount, 'credit' => 0, 'description' => 'Cost of goods sold'];
            $lines[] = ['account_id' => $inventoryId, 'debit' => 0, 'credit' => $amount, 'description' => 'Inventory sold'];
        }

        return $lines;
    }

    public function getDescription(Model $transaction): string
    {
        /** @var Invoice $transaction */
        return "Sales Invoice {$transaction->number} - {$transaction->customer->name}";
    }

    public function getReference(Model $transaction): string
    {
        /** @var Invoice $transaction */
        return $transaction->number;
    }
}
