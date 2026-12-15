<?php

namespace App\Services\Sales;

use App\Models\Customer;
use App\Models\CustomerStatement;
use App\Models\Invoice;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * G3-02: the figures on a Statement of Account, from CustomerLedger. The same array feeds the page,
 * the PDF and the frozen snapshot behind a shared link, so all three always agree.
 *
 * - Activity format: opening balance (day before `from`), every invoice / credit note / receipt in the
 *   period with a running balance, closing balance.
 * - Open-items format: the invoices still open on `to` plus unapplied credits; they add up to the
 *   same closing balance.
 * - Both carry the aging as at `to`.
 */
class CustomerStatementBuilder
{
    public const LOCALES = ['ms', 'en'];

    public function __construct(private readonly CustomerLedger $ledger) {}

    /**
     * Default period: from the 1st of the month of the oldest invoice still unpaid today, or the last
     * three calendar months when nothing is unpaid; to today.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function defaultPeriod(Customer $customer): array
    {
        $today = CarbonImmutable::today();

        $oldestOpen = Invoice::issued()
            ->where('customer_id', $customer->id)
            ->where('outstanding_amount', '>', 0)
            ->min('date');

        // A credit cash sale (hutang) still owed counts as open too.
        $oldestCredit = \App\Models\CashTransaction::outstandingCredit()
            ->where('customer_id', $customer->id)
            ->min('date');
        $oldestOpen = collect([$oldestOpen, $oldestCredit])->filter()->min();

        $from = $oldestOpen
            ? CarbonImmutable::parse($oldestOpen)->startOfMonth()
            : $today->subMonthsNoOverflow(2)->startOfMonth();

        return [$from->min($today), $today];
    }

    /** @return array<string, mixed> */
    public function build(Customer $customer, CarbonInterface $from, CarbonInterface $to, string $format = CustomerStatement::FORMAT_ACTIVITY): array
    {
        $from = CarbonImmutable::instance($from)->startOfDay();
        $to = CarbonImmutable::instance($to)->startOfDay();

        $statement = $this->ledger->statementLines($customer, $from, $to);
        $aging = $this->ledger->aging($customer, $to)['customers'][0] ?? null;

        $sum = fn (array $types, string $side) => CustomerLedger::money(array_sum(array_map(
            fn (array $l) => CustomerLedger::cents($l[$side]),
            array_filter($statement['lines'], fn (array $l) => in_array($l['type'], $types, true)),
        )));

        return [
            'format' => $format === CustomerStatement::FORMAT_OPEN_ITEMS ? CustomerStatement::FORMAT_OPEN_ITEMS : CustomerStatement::FORMAT_ACTIVITY,
            'from' => $statement['from'],
            'to' => $statement['to'],
            'generated_at' => now()->toIso8601String(),
            'customer' => self::customerDetails($customer),
            'summary' => [
                'opening' => $statement['opening'],
                // Credit cash sales are billed like invoices; payments on them are money received.
                'invoiced' => $sum(['invoice', 'credit_sale'], 'debit'),
                'received' => $sum(['receipt', 'credit_payment'], 'credit'),
                'credited' => $sum(['credit_note'], 'credit'),
                'closing' => $statement['closing'],
            ],
            'lines' => $statement['lines'],
            'open_items' => array_map(fn (array $i) => [
                'number' => $i['number'],
                'date' => $i['date'],
                'due_date' => $i['due_date'],
                'total' => $i['total'],
                'outstanding' => $i['outstanding'],
                'days_overdue' => $i['days_overdue'],
            ], $aging['invoices'] ?? []),
            'aging' => [
                'buckets' => $aging['buckets'] ?? array_fill_keys(CustomerLedger::BUCKETS, 0.0),
                'unapplied' => $aging['unapplied'] ?? 0.0,
                'total' => $aging['total'] ?? 0.0,
            ],
        ];
    }

    /** Saves what is being sent, so a link shows the same figures later. */
    public function snapshot(Customer $customer, CarbonInterface $from, CarbonInterface $to, string $format, string $locale): CustomerStatement
    {
        $data = $this->build($customer, $from, $to, $format);

        return CustomerStatement::create([
            'tenant_id' => $customer->tenant_id,
            'customer_id' => $customer->id,
            'period_from' => $data['from'],
            'period_to' => $data['to'],
            'format' => $data['format'],
            'locale' => in_array($locale, self::LOCALES, true) ? $locale : 'ms',
            'closing_balance' => $data['summary']['closing'],
            'data' => $data,
            'created_by' => auth()->id(),
        ]);
    }

    /** @return array{name: string, company_name: ?string, code: ?string, email: ?string, address: list<string>} */
    public static function customerDetails(Customer $customer): array
    {
        // address_line_* have accessors that read a legacy `address` column; use the stored values.
        $raw = $customer->getAttributes();
        $lines = array_values(array_filter(array_map('trim', [
            $raw['address_line_1'] ?? '', $raw['address_line_2'] ?? '', $raw['address_line_3'] ?? '',
        ])));

        if (! $lines && filled($customer->billing_address)) {
            $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', $customer->billing_address))));
        }

        $cityLine = trim(implode(' ', array_filter([$customer->postcode, $customer->city])));
        foreach ([$cityLine, $customer->state] as $extra) {
            if (filled($extra) && ! in_array($extra, $lines, true)) {
                $lines[] = $extra;
            }
        }

        return [
            'name' => $customer->company_name ?: $customer->name,
            'company_name' => $customer->company_name,
            'code' => $customer->code,
            'email' => $customer->email,
            'address' => $lines,
        ];
    }
}
