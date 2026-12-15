<?php

namespace App\Services\Sales;

use App\Models\BankAccount;
use App\Models\Customer;
use App\Models\DemandLetter;
use App\Models\DocumentDelivery;
use App\Models\Invoice;
use App\Services\NumberingService;
use App\Services\TenantContext;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * G3-03: Letters of Demand.
 *
 * - Refused when: the customer owes nothing, no invoice is overdue by at least
 *   `settings.demand.min_days_overdue` days (default 30), or the customer is marked in dispute.
 * - Warned (not refused): a reminder or demand letter went to the customer in the last 7 days, or a
 *   letter is still open.
 * - On issue, the invoices, amount, wording inputs and the PDF are stored and never change.
 * - Settled automatically once every invoice in it is paid (or voided); the company may withdraw it.
 *
 * Call inside the tenant's context.
 */
class DemandLetterService
{
    public const DEFAULT_MIN_DAYS_OVERDUE = 30;

    public const DEFAULT_DEADLINE_DAYS = 14;

    public const MIN_DEADLINE_DAYS = 7;

    public const MAX_DEADLINE_DAYS = 30;

    public const RECENT_DAYS = 7;

    public function __construct(
        private readonly CustomerLedger $ledger,
        private readonly NumberingService $numbering,
    ) {}

    public static function minDaysOverdue(): int
    {
        $days = (int) data_get(TenantContext::getTenant()?->settings, 'demand.min_days_overdue', self::DEFAULT_MIN_DAYS_OVERDUE);

        return max(1, $days ?: self::DEFAULT_MIN_DAYS_OVERDUE);
    }

    /**
     * What the issue form needs: refusals (blocking), warnings, the open invoices (overdue ones
     * ticked by default) and the balance.
     *
     * @return array{refusals: list<string>, warnings: list<string>, balance: float, invoices: list<array<string, mixed>>}
     */
    public function check(Customer $customer): array
    {
        $today = CarbonImmutable::today();
        $minDays = self::minDaysOverdue();
        $row = $this->ledger->aging($customer, $today)['customers'][0] ?? null;
        $balance = $row['total'] ?? 0.0;

        $invoices = array_map(fn (array $i) => [
            'id' => $i['id'],
            'number' => $i['number'],
            'date' => $i['date'],
            'due_date' => $i['due_date'],
            'total' => $i['total'],
            'outstanding' => $i['outstanding'],
            'days_overdue' => $i['days_overdue'],
            'eligible' => $i['days_overdue'] > 0,
            'suggested' => $i['days_overdue'] >= $minDays,
        ], array_values(array_filter(
            $row['invoices'] ?? [],
            // A demand letter cites invoices; credit cash sales still count in the balance.
            fn (array $i) => ($i['type'] ?? 'invoice') === 'invoice',
        )));

        $refusals = [];
        if ($customer->in_dispute) {
            $refusals[] = 'dispute';
        }
        if ($balance <= 0) {
            $refusals[] = 'no_balance';
        } elseif (! array_filter($invoices, fn ($i) => $i['suggested'])) {
            $refusals[] = 'not_overdue_enough';
        }

        $warnings = [];
        $since = now()->subDays(self::RECENT_DAYS);
        $recentReminder = DocumentDelivery::whereIn('purpose', ['reminder', DemandLetter::DELIVERY_PURPOSE])
            ->where('created_at', '>=', $since)
            ->where(fn ($q) => $q
                ->whereHasMorph('deliverable', [Invoice::class], fn ($i) => $i->where('customer_id', $customer->id))
                ->orWhereHasMorph('deliverable', [DemandLetter::class], fn ($d) => $d->where('customer_id', $customer->id)))
            ->exists();
        if ($recentReminder || DemandLetter::where('customer_id', $customer->id)->where('issued_on', '>=', $since->toDateString())->exists()) {
            $warnings[] = 'recent_contact';
        }
        if (DemandLetter::where('customer_id', $customer->id)->where('status', DemandLetter::STATUS_ISSUED)->exists()) {
            $warnings[] = 'open_letter';
        }

        return ['refusals' => $refusals, 'warnings' => $warnings, 'balance' => $balance, 'invoices' => $invoices];
    }

    /**
     * @param  array{invoice_ids: list<int>, deadline_days: int, locale: string, interest_rate?: ?string,
     *               interest_basis?: ?string, signatory_name: string, signatory_title?: ?string, use_signature?: bool}  $input
     */
    public function issue(Customer $customer, array $input): DemandLetter
    {
        return DB::transaction(function () use ($customer, $input) {
            // One letter at a time per customer: serialise on the customer row.
            Customer::whereKey($customer->id)->lockForUpdate()->first();

            $check = $this->check($customer->fresh());
            if ($check['refusals']) {
                throw ValidationException::withMessages(['customer' => $check['refusals']]);
            }

            $chosen = collect($check['invoices'])->whereIn('id', array_map('intval', $input['invoice_ids']));
            if ($chosen->count() !== count(array_unique($input['invoice_ids'])) || $chosen->contains(fn ($i) => ! $i['eligible'])) {
                throw ValidationException::withMessages(['invoice_ids' => 'Only this customer\'s overdue invoices can be included.']);
            }

            $amountCents = $chosen->sum(fn ($i) => CustomerLedger::cents($i['outstanding']));
            $issuedOn = CarbonImmutable::today();
            $deadlineDays = (int) $input['deadline_days'];
            $tenant = TenantContext::getTenant();
            $locale = in_array($input['locale'], CustomerStatementBuilder::LOCALES, true) ? $input['locale'] : 'ms';

            $interest = filled($input['interest_rate'] ?? null) && filled($input['interest_basis'] ?? null)
                ? ['rate' => (string) $input['interest_rate'], 'basis' => trim($input['interest_basis'])]
                : null;

            $letter = DemandLetter::create([
                'tenant_id' => $customer->tenant_id,
                'number' => $this->numbering->next('demand_letter'),
                'customer_id' => $customer->id,
                'issued_on' => $issuedOn->toDateString(),
                'deadline_on' => $issuedOn->addDays($deadlineDays)->toDateString(),
                'amount' => CustomerLedger::money($amountCents),
                'invoices' => $chosen->sortBy('due_date')->values()->map(fn ($i) => collect($i)->except(['eligible', 'suggested'])->all())->all(),
                'details' => [
                    'customer' => CustomerStatementBuilder::customerDetails($customer),
                    'company' => [
                        'name' => $tenant->name,
                        'registration' => $tenant->ssm_number ?: $tenant->brn,
                        'address' => array_values(array_filter([
                            $tenant->address_1,
                            $tenant->address_2,
                            trim(implode(' ', array_filter([$tenant->postcode, $tenant->city]))),
                            $tenant->state,
                        ])),
                        'phone' => $tenant->phone,
                        'email' => $tenant->email,
                    ],
                    'payment_accounts' => BankAccount::forDocuments($tenant->id)->map(fn ($a) => [
                        'bank_name' => $a->bank_name,
                        'holder' => $a->account_holder_name ?: $tenant->name,
                        'account_number' => $a->account_number,
                    ])->values()->all(),
                    'deadline_days' => $deadlineDays,
                    'interest' => $interest,
                    'signatory' => [
                        'name' => trim($input['signatory_name']),
                        'title' => filled($input['signatory_title'] ?? null) ? trim($input['signatory_title']) : null,
                        'signature' => ($input['use_signature'] ?? false) && $tenant->signature_path ? $tenant->signature_path : null,
                    ],
                ],
                'locale' => $locale,
                'status' => DemandLetter::STATUS_ISSUED,
                'pdf_path' => '',
                'issued_by' => auth()->id(),
            ]);

            $path = sprintf('demand-letters/%d/%s.pdf', $letter->tenant_id, $letter->number);
            Storage::disk(DemandLetter::DISK)->put($path, $this->render($letter));
            $letter->update(['pdf_path' => $path]);

            return $letter;
        });
    }

    /** The PDF bytes. Only used at issue; afterwards the stored file is the letter. */
    public function render(DemandLetter $letter): string
    {
        return Pdf::loadHTML($this->html($letter))->output();
    }

    public function html(DemandLetter $letter): string
    {
        $previous = App::getLocale();
        App::setLocale($letter->locale);

        try {
            return view('pdf.demand-letter', ['letter' => $letter, 'tenant' => $letter->tenant ?? TenantContext::getTenant()])->render();
        } finally {
            App::setLocale($previous);
        }
    }

    public function pdfContents(DemandLetter $letter): string
    {
        return Storage::disk(DemandLetter::DISK)->get($letter->pdf_path) ?? abort(404);
    }

    /** Marks a customer's open letters settled once all their invoices are paid or voided. */
    public function settleCovered(int $customerId): int
    {
        $settled = 0;

        DemandLetter::where('customer_id', $customerId)
            ->where('status', DemandLetter::STATUS_ISSUED)
            ->get()
            ->each(function (DemandLetter $letter) use (&$settled) {
                $stillOpen = Invoice::whereIn('id', $letter->invoiceIds())
                    ->whereNotIn('status', ['void', 'draft'])
                    ->where('outstanding_amount', '>', 0)
                    ->exists();

                if (! $stillOpen) {
                    $letter->update(['status' => DemandLetter::STATUS_SETTLED, 'settled_at' => now()]);
                    $settled++;
                }
            });

        return $settled;
    }

    public function withdraw(DemandLetter $letter, string $reason): void
    {
        if ($letter->status !== DemandLetter::STATUS_ISSUED) {
            throw ValidationException::withMessages(['status' => 'Only an open letter can be withdrawn.']);
        }

        $letter->update([
            'status' => DemandLetter::STATUS_WITHDRAWN,
            'withdrawn_at' => now(),
            'withdrawn_by' => auth()->id(),
            'withdraw_reason' => $reason,
        ]);
    }

    /** Invoice ids under an open letter (payment reminders pause for these). */
    public static function invoiceIdsUnderOpenLetters(): array
    {
        return DemandLetter::where('status', DemandLetter::STATUS_ISSUED)
            ->pluck('invoices')
            ->flatMap(fn ($invoices) => array_column($invoices ?? [], 'id'))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /** "LOD-2026-0001 issued 13 Dec, deadline 27 Dec" data for AR aging / statement, per customer. */
    public static function openLettersByCustomer(?array $customerIds = null): array
    {
        return DemandLetter::where('status', DemandLetter::STATUS_ISSUED)
            ->when($customerIds !== null, fn ($q) => $q->whereIn('customer_id', $customerIds))
            ->orderBy('issued_on')
            ->get(['id', 'customer_id', 'number', 'issued_on', 'deadline_on'])
            ->keyBy('customer_id')
            ->map(fn (DemandLetter $l) => [
                'id' => $l->id,
                'number' => $l->number,
                'issued_on' => $l->issued_on->toDateString(),
                'deadline_on' => $l->deadline_on->toDateString(),
            ])
            ->all();
    }
}
