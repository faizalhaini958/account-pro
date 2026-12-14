<?php

namespace App\Services;

use App\Models\DocumentNumbering;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * P2-01: the only way to get a document number.
 *
 * One counter row per tenant and document type in `document_numbering`, locked
 * with SELECT … FOR UPDATE. Call next() inside the transaction that inserts the
 * document: concurrent requests queue on the lock, and a failed insert rolls the
 * counter back, so numbers are neither duplicated nor skipped.
 *
 * Formats keep the numbers users already have. On first use the counter starts
 * after the highest number in the table, soft-deleted rows included.
 * Tokens: {Y} year, {Ymd} date, {n} the zero-padded sequence.
 */
class NumberingService
{
    /** type => [table, format, padding, extra where] */
    private const TYPES = [
        'invoice' => ['invoices', 'INV-{Ymd}-{n}', 4, []],
        'quotation' => ['quotations', 'QT-{Y}-{n}', 4, []],
        'receipt' => ['receipts', 'REC-{Ymd}-{n}', 4, []],
        'delivery_order' => ['delivery_orders', 'DO-{Y}-{n}', 4, []],
        'credit_note' => ['credit_notes', 'CN-{Y}-{n}', 4, []],
        'demand_letter' => ['demand_letters', 'LOD-{Y}-{n}', 4, []], // G3-03
        'purchase_invoice' => ['purchase_invoices', 'BILL-{n}', 5, []],
        'supplier_payment' => ['supplier_payments', 'PV-{n}', 5, []],
        'expense' => ['expenses', 'EXP-{n}', 5, []],
        'cash_sale' => ['cash_transactions', 'CS-{Ymd}-{n}', 4, ['type' => 'cash_sale']],
        'cash_expense' => ['cash_transactions', 'CE-{Ymd}-{n}', 4, ['type' => 'cash_expense']],
        // Shared by system postings (PostingService) and manual journals.
        'journal' => ['journal_entries', 'JE-{n}', 5, []],
    ];

    public function next(string $type): string
    {
        $config = self::TYPES[$type] ?? throw new InvalidArgumentException("Unknown document type [{$type}].");
        $tenantId = TenantContext::getTenantId() ?? throw new RuntimeException('Numbering requires a tenant context.');

        return DB::transaction(function () use ($type, $config, $tenantId) {
            [$table, $format, $padding] = $config;

            // Create the counter once, starting after the highest existing number.
            // insertOrIgnore + UNIQUE(tenant_id, document_type) makes this safe under concurrency.
            DB::table('document_numbering')->insertOrIgnore([
                'tenant_id' => $tenantId,
                'document_type' => $type,
                'prefix' => strstr($format, '{', true) ?: null,
                'format' => $format,
                'padding' => $padding,
                'next_number' => $this->highestExisting($tenantId, $config) + 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $row = DocumentNumbering::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('document_type', $type)
                ->lockForUpdate()
                ->firstOrFail();

            $sequence = (int) $row->next_number;
            $number = $this->format($row->format ?: $format, $sequence, (int) ($row->padding ?: $padding));

            // A number typed by hand or left by an old generator must never be reused.
            while ($this->exists($tenantId, $config, $number)) {
                $sequence++;
                $number = $this->format($row->format ?: $format, $sequence, (int) ($row->padding ?: $padding));
            }

            $row->forceFill(['next_number' => $sequence + 1])->save();

            return $number;
        });
    }

    private function format(string $format, int $sequence, int $padding): string
    {
        return strtr($format, [
            '{Ymd}' => now()->format('Ymd'),
            '{Y}' => now()->format('Y'),
            '{n}' => str_pad((string) $sequence, $padding, '0', STR_PAD_LEFT),
            // Legacy tokens of the document_numbering table default.
            '{year}' => now()->format('Y'),
            '{number}' => str_pad((string) $sequence, $padding, '0', STR_PAD_LEFT),
            '{prefix}' => '',
        ]);
    }

    /** Highest sequence already used for this type (any date/year, including soft-deleted rows). */
    private function highestExisting(int $tenantId, array $config): int
    {
        [$table, $format, , $where] = $config;

        $literalPrefix = strstr($format, '{', true) ?: '';
        $pattern = '/^'.strtr(preg_quote($format, '/'), [
            '\{Ymd\}' => '\d{8}',
            '\{Y\}' => '\d{4}',
            '\{n\}' => '(\d+)',
        ]).'$/';

        $max = 0;
        DB::table($table)
            ->where('tenant_id', $tenantId)
            ->where($where)
            ->where('number', 'like', $literalPrefix.'%')
            ->orderBy('id')
            ->select('id', 'number')
            ->chunk(1000, function ($rows) use ($pattern, &$max) {
                foreach ($rows as $row) {
                    if (preg_match($pattern, (string) $row->number, $m)) {
                        $max = max($max, (int) $m[1]);
                    }
                }
            });

        return $max;
    }

    private function exists(int $tenantId, array $config, string $number): bool
    {
        [$table] = $config;

        return DB::table($table)->where('tenant_id', $tenantId)->where('number', $number)->exists();
    }
}
