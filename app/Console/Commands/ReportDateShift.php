<?php

namespace App\Console\Commands;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P1-08: REPORT ONLY. Lists documents whose date may have been saved one day early.
 *
 * Forms sent JS Date objects, which serialise as UTC. A date picked from the calendar
 * (local midnight) always became the previous day; the default "today" became the
 * previous day only before 08:00 MYT. We cannot tell a shifted date from a genuine
 * "yesterday" entry, so this lists candidates (document date = day before it was
 * created) for tenants to check by hand. Nothing is changed.
 */
class ReportDateShift extends Command
{
    protected $signature = 'documents:report-date-shift
        {--tenant= : Only this tenant id}
        {--since= : Only documents created on/after this date (Y-m-d)}
        {--until= : Only documents created before this date (Y-m-d), e.g. the P1-08 release date}
        {--csv= : Also write the list to this CSV file}';

    protected $description = 'List documents whose date may have been saved one day early (UTC bug); report only';

    /** table => date column */
    private const TABLES = [
        'invoices' => 'date',
        'quotations' => 'date',
        'receipts' => 'date',
        'delivery_orders' => 'date',
        'credit_notes' => 'date',
        'purchase_invoices' => 'date',
        'supplier_payments' => 'date',
        'expenses' => 'date',
    ];

    public function handle(): int
    {
        $tz = config('app.timezone');
        $rows = [];

        foreach (self::TABLES as $table => $column) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            DB::table($table)
                ->whereNull('deleted_at')
                ->when($this->option('tenant'), fn ($q, $id) => $q->where('tenant_id', $id))
                ->when($this->option('since'), fn ($q, $d) => $q->where('created_at', '>=', $d))
                ->when($this->option('until'), fn ($q, $d) => $q->where('created_at', '<', $d))
                ->orderBy('id')
                ->select('id', 'tenant_id', 'number', $column, 'created_at')
                ->chunk(500, function ($chunk) use (&$rows, $table, $column, $tz) {
                    foreach ($chunk as $doc) {
                        if (! $doc->created_at || ! $doc->{$column}) {
                            continue;
                        }

                        // created_at is stored in the app timezone (Asia/Kuala_Lumpur).
                        $created = Carbon::parse($doc->created_at, $tz);
                        $date = Carbon::parse($doc->{$column}, $tz)->toDateString();

                        if ($date !== $created->copy()->subDay()->toDateString()) {
                            continue;
                        }

                        $rows[] = [
                            'tenant_id' => $doc->tenant_id,
                            'table' => $table,
                            'id' => $doc->id,
                            'number' => $doc->number,
                            'saved_date' => $date,
                            'created_at' => $created->format('Y-m-d H:i'),
                            'likely_date' => $created->toDateString(),
                            'note' => $created->hour < 8
                                ? 'created before 08:00: default date was shifted'
                                : 'shifted only if the date was picked from the calendar',
                        ];
                    }
                });
        }

        if ($rows === []) {
            $this->info('No candidate documents found.');

            return self::SUCCESS;
        }

        $this->table(array_keys($rows[0]), $rows);
        $this->info(count($rows).' candidate document(s). Nothing was changed; share the list with each tenant to check.');

        if ($path = $this->option('csv')) {
            $handle = fopen($path, 'w');
            fputcsv($handle, array_keys($rows[0]));
            foreach ($rows as $row) {
                fputcsv($handle, $row);
            }
            fclose($handle);
            $this->info("CSV written to {$path}");
        }

        return self::SUCCESS;
    }
}
