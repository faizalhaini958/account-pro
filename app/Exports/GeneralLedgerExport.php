<?php

namespace App\Exports;

use App\Models\ChartOfAccount;
use App\Services\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Collection;

class GeneralLedgerExport extends BaseExport
{
    protected string $title = 'General Ledger';
    protected ?int $accountId = null;

    public function __construct(
        array $dateRange = [],
        ?string $tenantName = null,
        ?int $accountId = null
    ) {
        parent::__construct($dateRange, $tenantName);
        $this->accountId = $accountId;
    }

    public function headings(): array
    {
        return [
            'Date',
            'Account Code',
            'Account Name',
            'Reference',
            'Description',
            'Debit',
            'Credit',
            'Running Balance',
        ];
    }

    public function collection(): Collection
    {
        $accounts = ChartOfAccount::withTrashed()
            ->when($this->accountId, fn ($q) => $q->whereKey($this->accountId))
            ->orderBy('code')
            ->get(['id', 'code', 'name', 'type']);

        $lines = DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_entries.tenant_id', TenantContext::getTenantId())
            ->where('journal_entries.status', 'posted')
            ->whereNull('journal_entries.deleted_at')
            ->whereIn('journal_lines.account_id', $accounts->pluck('id'))
            ->when($this->dateRange['from'] ?? null, fn ($q, $from) => $q->where('journal_entries.date', '>=', $from))
            ->when($this->dateRange['to'] ?? null, fn ($q, $to) => $q->where('journal_entries.date', '<=', $to))
            ->orderBy('journal_entries.date')
            ->orderBy('journal_entries.id')
            ->orderBy('journal_lines.id')
            ->get([
                'journal_lines.account_id', 'journal_lines.type', 'journal_lines.amount', 'journal_lines.description',
                'journal_entries.date', 'journal_entries.number', 'journal_entries.reference_number',
                'journal_entries.description as entry_description',
            ])
            ->groupBy('account_id');

        $openings = $this->openingBalances($accounts->pluck('id')->all());
        $data = collect();

        foreach ($accounts as $account) {
            $opening = $openings[$account->id] ?? 0.0;
            $accountLines = $lines->get($account->id, collect());
            if ($accountLines->isEmpty() && round($opening, 2) == 0) {
                continue;
            }

            // Running balance kept as debit − credit; shown with DR/CR by its sign.
            $balance = $opening;
            if (! empty($this->dateRange['from'])) {
                $data->push([
                    $this->formatDate($this->dateRange['from']), $account->code, $account->name,
                    '', 'Baki awal / Opening balance', '', '', $this->drCr($balance),
                ]);
            }

            foreach ($accountLines as $line) {
                $debit = $line->type === 'debit' ? (float) $line->amount : 0.0;
                $credit = $line->type === 'credit' ? (float) $line->amount : 0.0;
                $balance += $debit - $credit;

                $data->push([
                    $this->formatDate($line->date),
                    $account->code,
                    $account->name,
                    $line->reference_number ?: $line->number,
                    $line->description ?: ($line->entry_description ?: '-'),
                    $debit ? $this->formatCurrency($debit) : '',
                    $credit ? $this->formatCurrency($credit) : '',
                    $this->drCr($balance),
                ]);
            }
        }

        return $data;
    }

    /**
     * Debit − credit of posted lines before the start of the range, per account.
     *
     * @return array<int, float>
     */
    protected function openingBalances(array $accountIds): array
    {
        if (empty($this->dateRange['from'])) {
            return [];
        }

        return DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_entries.tenant_id', TenantContext::getTenantId())
            ->where('journal_entries.status', 'posted')
            ->whereNull('journal_entries.deleted_at')
            ->where('journal_entries.date', '<', $this->dateRange['from'])
            ->whereIn('journal_lines.account_id', $accountIds)
            ->groupBy('journal_lines.account_id')
            ->selectRaw("journal_lines.account_id, SUM(CASE WHEN journal_lines.type = 'debit' THEN journal_lines.amount ELSE -journal_lines.amount END) as balance")
            ->pluck('balance', 'account_id')
            ->map(fn ($v) => (float) $v)
            ->all();
    }

    private function drCr(float $balance): string
    {
        return $this->formatCurrency(abs($balance)) . ($balance < 0 ? ' CR' : ' DR');
    }
}
