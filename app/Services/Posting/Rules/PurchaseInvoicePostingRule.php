<?php

namespace App\Services\Posting\Rules;

use App\Models\PurchaseInvoice;
use App\Services\Posting\Contracts\PostingRuleInterface;
use App\Services\Posting\GLAccountResolver;
use Illuminate\Database\Eloquent\Model;

/**
 * P2-09: a supplier bill.
 *
 *   Dr Inventory           tracked stock lines (product's inventory account, else the inventory role)
 *   Dr Expense / COGS      other lines (line's expense account, else product's COGS account, else cogs role)
 *   Cr Accounts Payable    total
 *
 * Decision D2: Malaysian SST on purchases cannot be claimed, so each line's SST is
 * part of its cost (debited with the line), not a separate input-tax account.
 */
class PurchaseInvoicePostingRule implements PostingRuleInterface
{
    public function __construct(protected GLAccountResolver $glResolver) {}

    public function getJournalLines(Model $transaction): array
    {
        /** @var PurchaseInvoice $transaction */
        $transaction->loadMissing('items.product', 'supplier');

        $debits = [];
        foreach ($transaction->items as $item) {
            $product = $item->product;
            $isStock = $product && $product->type === 'product' && $product->track_inventory;

            $accountId = $isStock
                ? ($product->inventory_account_id ?: $this->glResolver->getAccountId('inventory'))
                : ($item->expense_account_id ?: $product?->cogs_account_id ?: $this->glResolver->getAccountId('cogs_account'));

            $debits[$accountId] = ($debits[$accountId] ?? 0) + (float) $item->total; // total includes SST (D2)
        }

        // Header-level differences (rounding, shipping) go to the first debit account.
        $difference = round((float) $transaction->total - array_sum($debits), 2);
        if ($debits === []) {
            $debits[$this->glResolver->getAccountId('cogs_account')] = 0;
        }
        if ($difference != 0) {
            $first = array_key_first($debits);
            $debits[$first] += $difference;
        }

        $lines = [];
        foreach ($debits as $accountId => $amount) {
            $lines[] = ['account_id' => $accountId, 'debit' => round($amount, 2), 'credit' => 0, 'description' => 'Purchase - '.$transaction->supplier?->name];
        }

        $lines[] = [
            'account_id' => $this->glResolver->getAccountId('ap_account'),
            'debit' => 0,
            'credit' => round((float) $transaction->total, 2),
            'description' => 'Accounts Payable - '.$transaction->supplier?->name,
        ];

        return $lines;
    }

    public function getDescription(Model $transaction): string
    {
        return "Purchase Invoice {$transaction->number} - {$transaction->supplier?->name}";
    }

    public function getReference(Model $transaction): string
    {
        return $transaction->number;
    }
}
