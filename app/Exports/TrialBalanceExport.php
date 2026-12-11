<?php

namespace App\Exports;

use App\Services\ReportService;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;

/**
 * Excel version of the on-screen trial balance: rows come from
 * ReportService::trialBalance() so both always agree.
 */
class TrialBalanceExport extends BaseExport implements WithColumnFormatting
{
    protected string $title = 'Trial Balance';

    protected ?string $asOfDate = null;

    protected ?array $report = null;

    /**
     * @param  array|null  $report  ReportService::trialBalance() output; computed for $asOfDate when null.
     */
    public function __construct(
        array $dateRange = [],
        ?string $tenantName = null,
        ?string $asOfDate = null,
        ?array $report = null
    ) {
        parent::__construct($dateRange, $tenantName);
        $this->asOfDate = $asOfDate ?? now()->toDateString();
        $this->report = $report;
    }

    public function headings(): array
    {
        return [
            'Account Code',
            'Account Name',
            'Type',
            'Debit',
            'Credit',
        ];
    }

    public function columnFormats(): array
    {
        return [
            'D' => NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1,
            'E' => NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1,
        ];
    }

    public function collection(): Collection
    {
        $report = $this->report
            ?? app(ReportService::class)->trialBalance(Carbon::parse($this->asOfDate));

        $data = collect($report['accounts'] ?? [])->map(fn (array $row) => [
            (string) $row['account_code'],
            $row['account_name'],
            ucfirst((string) $row['account_type']),
            round((float) $row['debit'], 2),
            round((float) $row['credit'], 2),
        ]);

        $data->push([
            '',
            'TOTAL',
            '',
            round((float) ($report['total_debit'] ?? 0), 2),
            round((float) ($report['total_credit'] ?? 0), 2),
        ]);

        return $data;
    }
}
