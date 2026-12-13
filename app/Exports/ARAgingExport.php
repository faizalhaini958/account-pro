<?php

namespace App\Exports;

use App\Services\Sales\CustomerLedger;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * AR aging per customer as at a date. G3-01: rebuilt on CustomerLedger, the same figures as the
 * screen. (Before, it called a Customer::invoices() relation that didn't exist, read `amount_paid`
 * instead of the balance, left out partly paid invoices and bucketed with the sign reversed.)
 */
class ARAgingExport extends BaseExport
{
    protected string $title = 'AR Aging Report';

    protected string $asOfDate;

    public function __construct(
        array $dateRange = [],
        ?string $tenantName = null,
        ?string $asOfDate = null
    ) {
        parent::__construct($dateRange, $tenantName);
        $this->asOfDate = $asOfDate ?? now()->toDateString();
    }

    public function headings(): array
    {
        return [
            'Customer',
            'Current',
            '1-30 Days',
            '31-60 Days',
            '61-90 Days',
            'Over 90 Days',
            'Unapplied Credits',
            'Total Outstanding',
        ];
    }

    public function collection(): Collection
    {
        $report = app(CustomerLedger::class)->aging(null, Carbon::parse($this->asOfDate));

        $row = fn (string $label, array $buckets, float $unapplied, float $total) => [
            $label,
            ...array_map(fn ($b) => $this->formatCurrency($buckets[$b]), CustomerLedger::BUCKETS),
            $this->formatCurrency($unapplied),
            $this->formatCurrency($total),
        ];

        return collect($report['customers'])
            ->map(fn (array $c) => $row($c['name'], $c['buckets'], $c['unapplied'], $c['total']))
            ->push($row('TOTAL (as of '.$report['as_of'].')', $report['totals'], $report['totals']['unapplied'], $report['grand_total']));
    }
}
