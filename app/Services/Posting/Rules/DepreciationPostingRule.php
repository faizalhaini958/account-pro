<?php

namespace App\Services\Posting\Rules;

use App\Models\Asset;
use App\Models\AssetDepreciation;
use App\Models\ChartOfAccount;
use App\Services\Posting\Contracts\PostingRuleInterface;
use App\Services\TenantContext;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * Monthly depreciation of one asset: Dr depreciation expense / Cr accumulated depreciation.
 *
 * Accounts: the asset's own override, then its category, then the default chart
 * (6290 Depreciation Expense; `settings.gl.accumulated_depreciation` or 1210).
 */
class DepreciationPostingRule implements PostingRuleInterface
{
    public const DEFAULT_EXPENSE_CODE = '6290';

    public const DEFAULT_ACCUMULATED_CODE = '1210';

    public function getJournalLines(Model $transaction): array
    {
        /** @var AssetDepreciation $transaction */
        $amount = $transaction->depreciation_amount;

        if ((float) $amount <= 0) {
            throw new RuntimeException("Depreciation {$transaction->id} has no amount to post.");
        }

        [$expenseAccountId, $accumulatedAccountId] = $this->accounts($transaction);

        return [
            ['account_id' => $expenseAccountId, 'debit' => $amount, 'credit' => 0, 'description' => 'Depreciation expense'],
            ['account_id' => $accumulatedAccountId, 'debit' => 0, 'credit' => $amount, 'description' => 'Accumulated depreciation'],
        ];
    }

    public function getDescription(Model $transaction): string
    {
        /** @var AssetDepreciation $transaction */
        $asset = $transaction->asset;

        return sprintf(
            'Depreciation %s - %s for %s',
            $asset->asset_code,
            $asset->name,
            Carbon::createFromDate($transaction->period_year, $transaction->period_month, 1)->format('F Y')
        );
    }

    public function getReference(Model $transaction): string
    {
        /** @var AssetDepreciation $transaction */
        return sprintf('DEP-%04d%02d-%s', $transaction->period_year, $transaction->period_month, $transaction->asset->asset_code);
    }

    /**
     * @return array{0: int, 1: int} [expense account id, accumulated depreciation account id]
     */
    public function accounts(AssetDepreciation $depreciation): array
    {
        $asset = $depreciation->asset;
        $category = $asset->category;

        $expense = $this->existing($asset->depreciation_account_id)
            ?? $this->existing($category?->depreciation_account_id)
            ?? $this->byCode(self::DEFAULT_EXPENSE_CODE);

        $accumulated = $this->resolveAccumulated($asset);

        if (! $expense || ! $accumulated) {
            throw new RuntimeException(
                "Asset {$asset->asset_code}: set the depreciation expense and accumulated depreciation accounts "
                .'on the asset or its category before posting.'
            );
        }

        return [$expense, $accumulated];
    }

    /**
     * The asset's accumulated depreciation account (also used when it is disposed of).
     */
    public function accumulatedAccountFor(Asset $asset): int
    {
        return $this->resolveAccumulated($asset) ?? throw new RuntimeException(
            "Asset {$asset->asset_code}: set the accumulated depreciation account on the asset or its category."
        );
    }

    private function resolveAccumulated(Asset $asset): ?int
    {
        return $this->existing($asset->accumulated_depreciation_account_id)
            ?? $this->existing($asset->category?->accumulated_depreciation_account_id)
            ?? $this->byCode(data_get(TenantContext::getTenant()?->settings, 'gl.accumulated_depreciation'))
            ?? $this->byCode(self::DEFAULT_ACCUMULATED_CODE);
    }

    private function existing(?int $accountId): ?int
    {
        return $accountId ? ChartOfAccount::whereKey($accountId)->value('id') : null;
    }

    private function byCode(?string $code): ?int
    {
        return $code
            ? ChartOfAccount::where('code', $code)->where('is_active', true)->value('id')
            : null;
    }
}
