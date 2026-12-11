<?php

namespace App\Services\Posting\Rules;

use App\Exceptions\DocumentStateException;
use App\Models\Asset;
use App\Models\ChartOfAccount;
use App\Services\Posting\Contracts\PostingRuleInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Disposal of a fixed asset (sold, scrapped, donated, ...): takes the asset off the books.
 *
 *   Dr  accumulated depreciation            accumulated depreciation to date
 *   Dr  proceeds account (bank / cash)      disposal amount, if any
 *   Dr  6340 Loss on disposal               book value - proceeds, when > 0
 *   Cr  asset cost account                  purchase cost
 *   Cr  4310 Gain on disposal               proceeds - book value, when > 0
 *
 * Gain falls back to 4300 Other Income and loss to 6900 Miscellaneous Expense when the
 * tenant has no 4310 / 6340. The asset and accumulated depreciation accounts follow
 * the asset, then its category (accumulated: then the depreciation defaults).
 *
 * The asset must carry the disposal fields (disposal_amount, disposal_account_id) before posting.
 */
class AssetDisposalPostingRule implements PostingRuleInterface
{
    public const GAIN_CODES = ['4310', '4300'];

    public const LOSS_CODES = ['6340', '6900'];

    public function __construct(private DepreciationPostingRule $depreciation) {}

    public function getJournalLines(Model $transaction): array
    {
        /** @var Asset $transaction */
        $cost = $this->cents($transaction->purchase_cost);
        $accumulated = $this->cents($transaction->accumulated_depreciation);
        $proceeds = $this->cents($transaction->disposal_amount);
        $gainLoss = $proceeds - ($cost - $accumulated); // > 0 gain, < 0 loss

        $lines = [];

        if ($accumulated > 0) {
            $lines[] = $this->line($this->depreciation->accumulatedAccountFor($transaction), $accumulated, 0, 'Accumulated depreciation written back');
        }
        if ($proceeds > 0) {
            $proceedsAccountId = $transaction->disposal_account_id
                ?? throw new DocumentStateException('Pilih akaun yang menerima hasil pelupusan. (Choose the account that received the disposal proceeds.)');
            $lines[] = $this->line($proceedsAccountId, $proceeds, 0, 'Disposal proceeds');
        }
        if ($cost > 0) {
            $lines[] = $this->line($this->assetAccountId($transaction), 0, $cost, 'Asset cost removed');
        }
        if ($gainLoss > 0) {
            $lines[] = $this->line($this->byCodes(self::GAIN_CODES, 'gain'), 0, $gainLoss, 'Gain on disposal');
        } elseif ($gainLoss < 0) {
            $lines[] = $this->line($this->byCodes(self::LOSS_CODES, 'loss'), -$gainLoss, 0, 'Loss on disposal');
        }

        return $lines;
    }

    public function getDescription(Model $transaction): string
    {
        /** @var Asset $transaction */
        return sprintf('Disposal of asset %s - %s (%s)', $transaction->asset_code, $transaction->name, $transaction->disposal_method);
    }

    public function getReference(Model $transaction): string
    {
        /** @var Asset $transaction */
        return 'DISP-'.$transaction->asset_code;
    }

    private function assetAccountId(Asset $asset): int
    {
        $id = $this->existing($asset->asset_account_id) ?? $this->existing($asset->category?->asset_account_id);

        return $id ?? throw new DocumentStateException(
            "Aset {$asset->asset_code}: tetapkan akaun GL aset pada aset atau kategorinya sebelum melupuskannya. "
            ."(Asset {$asset->asset_code}: set the asset GL account on the asset or its category before disposing of it.)"
        );
    }

    private function byCodes(array $codes, string $kind): int
    {
        foreach ($codes as $code) {
            if ($id = ChartOfAccount::where('code', $code)->where('is_active', true)->value('id')) {
                return $id;
            }
        }

        throw new DocumentStateException(
            'Tiada akaun untuk '.($kind === 'gain' ? 'keuntungan' : 'kerugian').' pelupusan aset ('.implode(' / ', $codes).'). '
            ."(No account for the {$kind} on asset disposal: add ".implode(' or ', $codes).' to the Chart of Accounts.)'
        );
    }

    private function existing(?int $accountId): ?int
    {
        return $accountId ? ChartOfAccount::whereKey($accountId)->value('id') : null;
    }

    private function cents(mixed $amount): int
    {
        return (int) round(((float) ($amount ?? 0)) * 100);
    }

    private function line(int $accountId, int $debitCents, int $creditCents, string $description): array
    {
        return [
            'account_id' => $accountId,
            'debit' => $debitCents / 100,
            'credit' => $creditCents / 100,
            'description' => $description,
        ];
    }
}
