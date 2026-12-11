<?php

namespace App\Services\Posting\Rules;

use App\Models\StockMovement;
use App\Services\Posting\Contracts\PostingRuleInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * P2-12: value of a manual stock movement.
 *
 *   increase:  Dr Inventory / Cr contra
 *   decrease:  Dr contra    / Cr Inventory
 *
 * The contra account is 3900 Opening Balance Equity for opening stock and the
 * COGS account for adjustments (shrinkage, counts).
 */
class InventoryAdjustmentPostingRule implements PostingRuleInterface
{
    public function __construct(private int $inventoryAccountId, private int $contraAccountId) {}

    public function getJournalLines(Model $transaction): array
    {
        /** @var StockMovement $transaction */
        $amount = round(abs((float) $transaction->total_cost), 2);
        $increase = (float) $transaction->quantity > 0;

        return [
            ['account_id' => $increase ? $this->inventoryAccountId : $this->contraAccountId, 'debit' => $amount, 'credit' => 0],
            ['account_id' => $increase ? $this->contraAccountId : $this->inventoryAccountId, 'debit' => 0, 'credit' => $amount],
        ];
    }

    public function getDescription(Model $transaction): string
    {
        return 'Stock adjustment - '.$transaction->product?->name.': '.$transaction->reference;
    }

    public function getReference(Model $transaction): string
    {
        return 'STK-'.$transaction->id;
    }
}
