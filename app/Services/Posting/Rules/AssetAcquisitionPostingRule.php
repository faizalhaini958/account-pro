<?php

namespace App\Services\Posting\Rules;

use App\Exceptions\DocumentStateException;
use App\Models\Asset;
use App\Models\ChartOfAccount;
use App\Services\Posting\Contracts\PostingRuleInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Purchase of a fixed asset, posted when the asset is created:
 *
 *   Dr  asset cost account (asset, then its category)   purchase cost
 *   Cr  paid:    the account it was paid from or financed by (bank, cash, credit card, hire purchase)
 *       opening: 3900 Opening Balance Equity (owned before the company started using the app)
 *
 * acquisition_method "recorded" means the purchase is already in the ledger (a purchase
 * invoice or expense to the asset account): nothing is posted.
 */
class AssetAcquisitionPostingRule implements PostingRuleInterface
{
    public const OPENING_EQUITY_CODE = '3900';

    public function getJournalLines(Model $transaction): array
    {
        /** @var Asset $transaction */
        $cost = round((float) $transaction->purchase_cost, 2);

        if (! $this->posts($transaction) || $cost <= 0) {
            return [];
        }

        return [
            ['account_id' => $this->assetAccountId($transaction), 'debit' => $cost, 'credit' => 0, 'description' => 'Asset cost'],
            ['account_id' => $this->creditAccountId($transaction), 'debit' => 0, 'credit' => $cost,
                'description' => $transaction->acquisition_method === 'opening' ? 'Asset owned at the opening date' : 'Asset purchase paid / financed'],
        ];
    }

    public function getDescription(Model $transaction): string
    {
        /** @var Asset $transaction */
        return sprintf('Acquisition of asset %s - %s', $transaction->asset_code, $transaction->name);
    }

    public function getReference(Model $transaction): string
    {
        /** @var Asset $transaction */
        return 'ACQ-'.$transaction->asset_code;
    }

    /** Whether this asset's acquisition goes to the ledger at all. */
    public function posts(Asset $asset): bool
    {
        return in_array($asset->acquisition_method, ['paid', 'opening'], true);
    }

    /** The asset's cost account: its own, then its category's; null when neither is set. */
    public function resolveAssetAccountId(Asset $asset): ?int
    {
        foreach ([$asset->asset_account_id, $asset->category?->asset_account_id] as $id) {
            if ($id && ChartOfAccount::whereKey($id)->exists()) {
                return (int) $id;
            }
        }

        return null;
    }

    private function assetAccountId(Asset $asset): int
    {
        return $this->resolveAssetAccountId($asset) ?? throw new DocumentStateException(
            "Aset {$asset->asset_code}: tetapkan akaun GL aset pada aset atau kategorinya. "
            ."(Asset {$asset->asset_code}: set the asset GL account on the asset or its category.)"
        );
    }

    private function creditAccountId(Asset $asset): int
    {
        if ($asset->acquisition_method === 'opening') {
            return ChartOfAccount::where('code', self::OPENING_EQUITY_CODE)->value('id') ?? throw new DocumentStateException(
                'Tiada akaun 3900 Ekuiti Baki Pembukaan dalam Carta Akaun. (No 3900 Opening Balance Equity account in the Chart of Accounts.)'
            );
        }

        return $asset->acquisition_account_id ?? throw new DocumentStateException(
            'Pilih akaun yang membayar atau membiayai aset ini. (Choose the account that paid for or financed this asset.)'
        );
    }
}
