<?php

namespace App\Http\Controllers\Sales;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\CustomerStatement;
use App\Services\Sales\CustomerStatementBuilder;
use App\Services\Sales\CustomerStatementPdf;
use App\Services\Sales\StatementSender;
use App\Services\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * G3-02: Statement of Account for one customer (page, PDF, email, customer link) and the monthly
 * bulk send. Figures come from CustomerStatementBuilder; sends freeze a CustomerStatement.
 */
class CustomerStatementController extends Controller
{
    public function __construct(
        private readonly CustomerStatementBuilder $builder,
        private readonly StatementSender $sender,
    ) {}

    public function show(Request $request, Customer $customer): Response
    {
        [$from, $to, $format, $locale] = $this->period($request, $customer);
        $data = $this->builder->build($customer, $from, $to, $format);
        $tenant = TenantContext::getTenant();

        return Inertia::render('Sales/Statements/Show', [
            'customer' => [
                'id' => $customer->id,
                'name' => $customer->name,
                'email' => $customer->email,
                'in_dispute' => (bool) $customer->in_dispute,
                'dispute_note' => $customer->dispute_note,
            ],
            // G3-03
            'demandLetter' => \App\Support\Modules::enabled('demand_letters')
                ? (\App\Services\Sales\DemandLetterService::openLettersByCustomer([$customer->id])[$customer->id] ?? null)
                : null,
            'demandLettersEnabled' => \App\Support\Modules::enabled('demand_letters'),
            'filters' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'format' => $format, 'locale' => $locale],
            'statement' => $data,
            'emailDefaults' => collect(CustomerStatementBuilder::LOCALES)->mapWithKeys(fn ($l) => [
                $l => StatementSender::emailDefaults($customer, $tenant->name, $from, $to, $data['summary']['closing'], $l),
            ]),
            'deliveries' => StatementSender::deliveries($customer),
        ]);
    }

    public function pdf(Request $request, Customer $customer): HttpResponse
    {
        [$from, $to, $format, $locale] = $this->period($request, $customer);
        $data = $this->builder->build($customer, $from, $to, $format);

        return app(CustomerStatementPdf::class)
            ->make(TenantContext::getTenant(), $data, $locale)
            ->download(CustomerStatementPdf::filename($data));
    }

    public function email(Request $request, Customer $customer): RedirectResponse
    {
        $this->authorize('sales.create');
        [$from, $to, $format, $locale] = $this->period($request, $customer);

        // `recipient`, not `to`: `to` is the period end in the query string.
        $validated = $request->validate([
            'recipient' => 'required|email:rfc|max:255',
            'cc' => 'nullable|email:rfc|max:255',
            'subject' => 'required|string|max:200',
            'body' => 'required|string|max:5000',
            'attach_pdf' => 'boolean',
        ]);
        $mail = ['to' => $validated['recipient']] + $validated;

        $this->sender->email($customer, $from, $to, $format, $locale, $mail);

        return back()->with('success', "Penyata dihantar ke {$mail['to']}. (Statement queued for sending.)");
    }

    public function link(Request $request, Customer $customer): JsonResponse
    {
        $this->authorize('sales.create');
        [$from, $to, $format, $locale] = $this->period($request, $customer);

        ['url' => $url] = $this->sender->link($customer, $from, $to, $format, $locale);

        return response()->json(['url' => $url]);
    }

    // ---- bulk ------------------------------------------------------------------------------------

    public function index(Request $request): Response
    {
        $validated = $request->validate(['month' => 'nullable|date_format:Y-m']);
        $month = $validated['month'] ?? now()->subMonthNoOverflow()->format('Y-m');
        [$from, $to] = StatementSender::monthPeriod($month);
        $tenant = TenantContext::getTenant();

        return Inertia::render('Sales/Statements/Index', [
            'month' => $month,
            'period' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'candidates' => $this->sender->monthlyCandidates($to),
            'settings' => [
                'monthly_auto' => (bool) data_get($tenant->settings, StatementSender::MONTHLY_SETTING, false),
                'locale' => self::tenantLocale(),
            ],
            'canEditSettings' => $request->user()->can('settings.edit'),
            'recent' => StatementSender::deliveries(null, 50),
        ]);
    }

    public function sendMonth(Request $request): RedirectResponse
    {
        $this->authorize('sales.create');

        $validated = $request->validate([
            'month' => 'required|date_format:Y-m|before_or_equal:'.now()->format('Y-m'),
            'customer_ids' => 'required|array|min:1|max:'.StatementSender::BULK_LIMIT,
            'customer_ids.*' => 'integer',
            'locale' => 'required|in:'.implode(',', CustomerStatementBuilder::LOCALES),
            'attach_pdf' => 'boolean',
        ]);

        $result = $this->sender->sendMonth(
            $validated['month'],
            $validated['locale'],
            (bool) ($validated['attach_pdf'] ?? true),
            array_map('intval', $validated['customer_ids']),
        );

        return back()->with('success', "{$result['sent']} penyata dihantar, {$result['skipped']} dilangkau. ({$result['sent']} statement(s) queued, {$result['skipped']} skipped.)");
    }

    public function settings(Request $request): RedirectResponse
    {
        $this->authorize('settings.edit');

        $validated = $request->validate([
            'monthly_auto' => 'required|boolean',
            'locale' => 'required|in:'.implode(',', CustomerStatementBuilder::LOCALES),
        ]);

        $tenant = TenantContext::getTenant();
        $settings = $tenant->settings ?? [];
        data_set($settings, StatementSender::MONTHLY_SETTING, (bool) $validated['monthly_auto']);
        data_set($settings, StatementSender::LOCALE_SETTING, $validated['locale']);
        $tenant->update(['settings' => $settings]);

        return back()->with('success', 'Tetapan disimpan. (Settings saved.)');
    }

    public static function tenantLocale(): string
    {
        $locale = data_get(TenantContext::getTenant()?->settings, StatementSender::LOCALE_SETTING, 'ms');

        return in_array($locale, CustomerStatementBuilder::LOCALES, true) ? $locale : 'ms';
    }

    /**
     * Period, format and language from the query/body; defaults from CustomerStatementBuilder.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: string, 3: string}
     */
    private function period(Request $request, Customer $customer): array
    {
        $validated = $request->validate([
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'format' => 'nullable|in:'.CustomerStatement::FORMAT_ACTIVITY.','.CustomerStatement::FORMAT_OPEN_ITEMS,
            'locale' => 'nullable|in:'.implode(',', CustomerStatementBuilder::LOCALES),
        ]);

        [$defaultFrom, $defaultTo] = $this->builder->defaultPeriod($customer);
        $from = isset($validated['from']) ? CarbonImmutable::parse($validated['from']) : $defaultFrom;
        $to = isset($validated['to']) ? CarbonImmutable::parse($validated['to']) : $defaultTo;

        if ($from->gt($to)) {
            $from = $to->startOfMonth();
        }
        if ($from->diffInYears($to) >= 5) {
            abort(422, 'The statement period can be at most 5 years.');
        }

        return [
            $from,
            $to,
            $validated['format'] ?? CustomerStatement::FORMAT_ACTIVITY,
            // G0-03: the customer's document language unless one is chosen.
            $validated['locale'] ?? \App\Support\DocumentLocale::for($customer),
        ];
    }
}
