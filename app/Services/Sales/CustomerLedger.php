<?php

namespace App\Services\Sales;

use App\Models\CashTransaction;
use App\Models\CashTransactionPayment;
use App\Models\CreditNote;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Receipt;
use App\Models\ReceiptAllocation;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * G3-01: what a customer owes, as at any date, from the documents (invoices, receipts, credit notes).
 * The GL has no customer sub-ledger, so this is document-based like AR aging always was.
 *
 * - Balance as at D = issued invoices dated ≤ D − non-void receipts dated ≤ D − posted credit notes
 *   dated ≤ D. Receipt totals, not allocations: unallocated money still reduces what is owed.
 * - An invoice's outstanding as at D = total − allocations from non-void receipts dated ≤ D − its
 *   posted credit notes dated ≤ D (never below 0).
 * - Status is read as it is now: a receipt or invoice voided after D is treated as void on D too.
 *   Statements are regenerated from current data, so a re-run shows the corrected figures.
 * - Cash receipts sold on credit (hutang) count like invoices due on their own date: a confirmed
 *   credit sale is owed, and each non-void payment collected on it reduces what is owed.
 * - Customer opening balances entered only in the GL are not here (same as AR aging before G3-01).
 * - All sums are in integer cents (bcmath on the decimal strings); floats only on the way out.
 */
class CustomerLedger
{
    public const BUCKETS = ['current', '1_30', '31_60', '61_90', 'over_90'];

    public function balanceAsOf(Customer $customer, CarbonInterface $date): float
    {
        return self::money($this->balanceCentsAsOf($customer->id, $date));
    }

    public function invoiceOutstandingAsOf(Invoice $invoice, CarbonInterface $date): float
    {
        $paid = $this->allocatedCents([$invoice->id], $date)[$invoice->id] ?? 0;
        $credited = $this->linkedCreditCents([$invoice->id], $date)[$invoice->id] ?? 0;

        return self::money(max(0, self::cents($invoice->total) - $paid - $credited));
    }

    /**
     * Statement of account: opening balance (as at the day before $from), every invoice, receipt and
     * credit note dated in [$from, $to] with a running balance, then the closing balance.
     *
     * @return array{customer_id: int, from: string, to: string, opening: float, closing: float,
     *               total_debit: float, total_credit: float, lines: list<array<string, mixed>>}
     */
    public function statementLines(Customer $customer, CarbonInterface $from, CarbonInterface $to): array
    {
        $from = CarbonImmutable::instance($from)->startOfDay();
        $to = CarbonImmutable::instance($to)->startOfDay();
        $opening = $this->balanceCentsAsOf($customer->id, $from->subDay());

        $lines = collect()
            ->concat(Invoice::issued()->where('customer_id', $customer->id)
                ->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)
                ->get(['id', 'number', 'date', 'due_date', 'total'])
                ->map(fn (Invoice $i) => [
                    'type' => 'invoice', 'id' => $i->id, 'number' => $i->number, 'date' => $i->date,
                    'due_date' => $i->due_date?->toDateString(), 'reference' => null,
                    'debit' => self::cents($i->total), 'credit' => 0, 'order' => 0,
                ]))
            ->concat(CreditNote::where('customer_id', $customer->id)->where('status', 'posted')
                ->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)
                ->with('invoice:id,number')
                ->get(['id', 'number', 'date', 'total', 'invoice_id'])
                ->map(fn (CreditNote $c) => [
                    'type' => 'credit_note', 'id' => $c->id, 'number' => $c->number, 'date' => $c->date,
                    'due_date' => null, 'reference' => $c->invoice?->number,
                    'debit' => 0, 'credit' => self::cents($c->total), 'order' => 1,
                ]))
            ->concat(Receipt::where('customer_id', $customer->id)->where('status', '!=', 'void')
                ->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)
                ->get(['id', 'number', 'date', 'amount', 'reference_number'])
                ->map(fn (Receipt $r) => [
                    'type' => 'receipt', 'id' => $r->id, 'number' => $r->number, 'date' => $r->date,
                    'due_date' => null, 'reference' => $r->reference_number,
                    'debit' => 0, 'credit' => self::cents($r->amount), 'order' => 2,
                ]))
            ->concat($this->creditSales()->where('customer_id', $customer->id)
                ->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)
                ->get(['id', 'number', 'date', 'total', 'reference_number'])
                ->map(fn (CashTransaction $c) => [
                    'type' => 'credit_sale', 'id' => $c->id, 'number' => $c->number, 'date' => $c->date,
                    'due_date' => $c->date->toDateString(), 'reference' => $c->reference_number,
                    'debit' => self::cents($c->total), 'credit' => 0, 'order' => 0,
                ]))
            ->concat($this->creditPayments([$customer->id])
                ->whereDate('cash_transaction_payments.date', '>=', $from)->whereDate('cash_transaction_payments.date', '<=', $to)
                ->with('cashTransaction:id,number')
                ->get(['cash_transaction_payments.id', 'cash_transaction_payments.date', 'cash_transaction_payments.amount',
                    'cash_transaction_payments.reference_number', 'cash_transaction_payments.cash_transaction_id'])
                ->map(fn (CashTransactionPayment $p) => [
                    // A payment has no number of its own: it is shown under its sale's number.
                    'type' => 'credit_payment', 'id' => $p->id, 'source_id' => $p->cash_transaction_id,
                    'number' => $p->cashTransaction?->number, 'date' => $p->date,
                    'due_date' => null, 'reference' => $p->reference_number,
                    'debit' => 0, 'credit' => self::cents($p->amount), 'order' => 2,
                ]))
            ->sortBy(fn (array $l) => sprintf('%s-%d-%012d', $l['date']->toDateString(), $l['order'], $l['id']))
            ->values();

        $running = $opening;
        $debit = 0;
        $credit = 0;
        $out = [];
        foreach ($lines as $line) {
            $running += $line['debit'] - $line['credit'];
            $debit += $line['debit'];
            $credit += $line['credit'];
            $out[] = [
                'type' => $line['type'],
                'id' => $line['id'],
                'source_id' => $line['source_id'] ?? $line['id'],
                'number' => $line['number'],
                'date' => $line['date']->toDateString(),
                'due_date' => $line['due_date'],
                'reference' => $line['reference'],
                'debit' => self::money($line['debit']),
                'credit' => self::money($line['credit']),
                'balance' => self::money($running),
            ];
        }

        return [
            'customer_id' => $customer->id,
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'opening' => self::money($opening),
            'closing' => self::money($running),
            'total_debit' => self::money($debit),
            'total_credit' => self::money($credit),
            'lines' => $out,
        ];
    }

    /**
     * Aging as at a date, per invoice and per customer. Buckets by days past the due date (an invoice
     * without one is due on its own date). Credits not tied to an aged invoice (unallocated receipts,
     * credit notes without an invoice, over-credits) are shown per customer as `unapplied` (≤ 0), so
     * each customer's total equals balanceAsOf().
     *
     * @return array{as_of: string, customers: list<array<string, mixed>>, totals: array<string, float>, grand_total: float}
     */
    public function aging(?Customer $only, CarbonInterface $asOf): array
    {
        $asOf = CarbonImmutable::instance($asOf)->startOfDay();

        $invoices = Invoice::issued()
            ->whereDate('date', '<=', $asOf)
            ->when($only, fn ($q) => $q->where('customer_id', $only->id))
            ->get(['id', 'customer_id', 'number', 'date', 'due_date', 'total']);

        $ids = $invoices->pluck('id')->all();
        $allocated = $this->allocatedCents($ids, $asOf);
        $credited = $this->linkedCreditCents($ids, $asOf);

        $creditSales = $this->creditSales()
            ->whereDate('date', '<=', $asOf)
            ->when($only, fn ($q) => $q->where('customer_id', $only->id))
            ->get(['id', 'customer_id', 'number', 'date', 'total']);
        $collected = $this->collectedCents($creditSales->pluck('id')->all(), $asOf);

        $customerIds = $only ? [$only->id] : $invoices->pluck('customer_id')
            ->merge($creditSales->pluck('customer_id'))
            ->merge($this->customersWithCredits($asOf))
            ->unique()->values()->all();
        $balances = $this->balanceCentsByCustomer($customerIds, $asOf);
        $customers = Customer::withTrashed()->whereIn('id', $customerIds)->get(['id', 'name'])->keyBy('id');

        $byCustomer = [];
        foreach ($invoices as $invoice) {
            $outstanding = max(0, self::cents($invoice->total) - ($allocated[$invoice->id] ?? 0) - ($credited[$invoice->id] ?? 0));
            if ($outstanding === 0) {
                continue;
            }

            $due = CarbonImmutable::instance($invoice->due_date ?? $invoice->date)->startOfDay();
            $daysOverdue = (int) $due->diffInDays($asOf, false);
            $bucket = self::bucketFor($daysOverdue);

            $byCustomer[$invoice->customer_id][] = [
                'type' => 'invoice',
                'id' => $invoice->id,
                'number' => $invoice->number,
                'date' => $invoice->date->toDateString(),
                'due_date' => $due->toDateString(),
                'total' => self::cents($invoice->total),
                'outstanding' => $outstanding,
                'days_overdue' => max(0, $daysOverdue),
                'bucket' => $bucket,
            ];
        }

        // A credit sale has no terms: it is due on the day of the sale.
        foreach ($creditSales as $sale) {
            $outstanding = max(0, self::cents($sale->total) - ($collected[$sale->id] ?? 0));
            if ($outstanding === 0) {
                continue;
            }

            $due = CarbonImmutable::instance($sale->date)->startOfDay();
            $daysOverdue = (int) $due->diffInDays($asOf, false);

            $byCustomer[$sale->customer_id][] = [
                'type' => 'credit_sale',
                'id' => $sale->id,
                'number' => $sale->number,
                'date' => $due->toDateString(),
                'due_date' => $due->toDateString(),
                'total' => self::cents($sale->total),
                'outstanding' => $outstanding,
                'days_overdue' => max(0, $daysOverdue),
                'bucket' => self::bucketFor($daysOverdue),
            ];
        }

        $totals = array_fill_keys([...self::BUCKETS, 'unapplied'], 0);
        $rows = [];
        foreach ($customerIds as $customerId) {
            $lines = $byCustomer[$customerId] ?? [];
            $buckets = array_fill_keys(self::BUCKETS, 0);
            foreach ($lines as $line) {
                $buckets[$line['bucket']] += $line['outstanding'];
            }
            $balance = $balances[$customerId] ?? 0;
            $unapplied = $balance - array_sum($buckets);

            if ($balance === 0 && ! $lines) {
                continue;
            }

            foreach (self::BUCKETS as $b) {
                $totals[$b] += $buckets[$b];
            }
            $totals['unapplied'] += $unapplied;

            usort($lines, fn ($a, $b) => [$a['due_date'], $a['type'], $a['id']] <=> [$b['due_date'], $b['type'], $b['id']]);

            $rows[] = [
                'id' => $customerId,
                'name' => $customers[$customerId]->name ?? '?',
                'buckets' => array_map(self::money(...), $buckets),
                'unapplied' => self::money($unapplied),
                'total' => self::money($balance),
                'invoices' => array_map(fn ($l) => [
                    ...$l,
                    'total' => self::money($l['total']),
                    'outstanding' => self::money($l['outstanding']),
                ], $lines),
            ];
        }

        usort($rows, fn ($a, $b) => strcasecmp($a['name'], $b['name']));

        return [
            'as_of' => $asOf->toDateString(),
            'customers' => $rows,
            'totals' => array_map(self::money(...), $totals),
            'grand_total' => self::money(array_sum($totals)),
        ];
    }

    public static function bucketFor(int $daysOverdue): string
    {
        return match (true) {
            $daysOverdue <= 0 => 'current',
            $daysOverdue <= 30 => '1_30',
            $daysOverdue <= 60 => '31_60',
            $daysOverdue <= 90 => '61_90',
            default => 'over_90',
        };
    }

    /** "1234.50" → 123450. bcmath on the string, so no float rounding. */
    public static function cents(string|int|float|null $amount): int
    {
        if ($amount === null || $amount === '') {
            return 0;
        }

        return (int) bcmul(is_float($amount) ? number_format($amount, 2, '.', '') : (string) $amount, '100', 0);
    }

    public static function money(int $cents): float
    {
        return round($cents / 100, 2);
    }

    // ---- queries ----------------------------------------------------------------------------------

    private function balanceCentsAsOf(int $customerId, CarbonInterface $date): int
    {
        return $this->balanceCentsByCustomer([$customerId], $date)[$customerId] ?? 0;
    }

    /** @return array<int, int> customer id => balance in cents */
    private function balanceCentsByCustomer(array $customerIds, CarbonInterface $date): array
    {
        if (! $customerIds) {
            return [];
        }

        $sum = fn ($query, string $column) => $query->whereIn('customer_id', $customerIds)
            ->whereDate('date', '<=', $date)
            ->groupBy('customer_id')
            ->selectRaw("customer_id, SUM({$column}) as amount")
            ->pluck('amount', 'customer_id');

        $invoiced = $sum(Invoice::issued(), 'total');
        $received = $sum(Receipt::where('status', '!=', 'void'), 'amount');
        $credited = $sum(CreditNote::where('status', 'posted'), 'total');
        $soldOnCredit = $sum($this->creditSales(), 'total');
        $collected = $this->creditPayments($customerIds)
            ->whereDate('cash_transaction_payments.date', '<=', $date)
            ->groupBy('cash_transactions.customer_id')
            ->selectRaw('cash_transactions.customer_id, SUM(cash_transaction_payments.amount) as amount')
            ->pluck('amount', 'customer_id');

        $out = [];
        foreach ($customerIds as $id) {
            $out[$id] = self::cents($invoiced[$id] ?? 0) + self::cents($soldOnCredit[$id] ?? 0)
                - self::cents($received[$id] ?? 0) - self::cents($credited[$id] ?? 0) - self::cents($collected[$id] ?? 0);
        }

        return $out;
    }

    /** @return array<int, int> invoice id => cents allocated from non-void receipts dated ≤ $date */
    private function allocatedCents(array $invoiceIds, CarbonInterface $date): array
    {
        if (! $invoiceIds) {
            return [];
        }

        return ReceiptAllocation::whereIn('invoice_id', $invoiceIds)
            ->whereHas('receipt', fn ($q) => $q->where('status', '!=', 'void')->whereDate('date', '<=', $date))
            ->groupBy('invoice_id')
            ->selectRaw('invoice_id, SUM(amount) as amount')
            ->pluck('amount', 'invoice_id')
            ->map(fn ($v) => self::cents($v))
            ->all();
    }

    /** @return array<int, int> invoice id => cents of its posted credit notes dated ≤ $date */
    private function linkedCreditCents(array $invoiceIds, CarbonInterface $date): array
    {
        if (! $invoiceIds) {
            return [];
        }

        return CreditNote::whereIn('invoice_id', $invoiceIds)
            ->where('status', 'posted')
            ->whereDate('date', '<=', $date)
            ->groupBy('invoice_id')
            ->selectRaw('invoice_id, SUM(total) as amount')
            ->pluck('amount', 'invoice_id')
            ->map(fn ($v) => self::cents($v))
            ->all();
    }

    /** Confirmed cash receipts sold on credit (hutang) to a named customer. */
    private function creditSales()
    {
        return CashTransaction::query()
            ->where('type', 'cash_sale')
            ->where('payment_method', 'credit')
            ->where('status', 'posted')
            ->whereNotNull('customer_id');
    }

    /** Non-void payments collected on confirmed credit sales of these customers (joined to the sale). */
    private function creditPayments(array $customerIds)
    {
        return CashTransactionPayment::query()
            ->join('cash_transactions', 'cash_transactions.id', '=', 'cash_transaction_payments.cash_transaction_id')
            ->where('cash_transaction_payments.status', 'posted')
            ->where('cash_transactions.status', 'posted')
            ->whereNull('cash_transactions.deleted_at')
            ->whereIn('cash_transactions.customer_id', $customerIds);
    }

    /** @return array<int, int> credit sale id => cents collected by payments dated ≤ $date */
    private function collectedCents(array $saleIds, CarbonInterface $date): array
    {
        if (! $saleIds) {
            return [];
        }

        return CashTransactionPayment::whereIn('cash_transaction_id', $saleIds)
            ->where('status', 'posted')
            ->whereDate('date', '<=', $date)
            ->groupBy('cash_transaction_id')
            ->selectRaw('cash_transaction_id, SUM(amount) as amount')
            ->pluck('amount', 'cash_transaction_id')
            ->map(fn ($v) => self::cents($v))
            ->all();
    }

    /** Customers with receipts or credit notes but possibly no open invoices (credit balances). */
    private function customersWithCredits(CarbonInterface $date): Collection
    {
        return Receipt::where('status', '!=', 'void')->whereDate('date', '<=', $date)->distinct()->pluck('customer_id')
            ->merge(CreditNote::where('status', 'posted')->whereDate('date', '<=', $date)->distinct()->pluck('customer_id'));
    }
}
