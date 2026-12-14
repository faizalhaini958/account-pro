<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\CustomerStatement;
use App\Models\DemandLetter;
use App\Models\DocumentShare;
use App\Models\Invoice;
use App\Services\Sales\CustomerStatementPdf;
use App\Services\Sales\DemandLetterService;
use App\Services\Payments\Chip\ChipException;
use App\Services\Payments\PayNowService;
use App\Services\Sales\InvoicePdf;
use App\Services\Sharing\DocumentShareService;
use App\Services\TenantContext;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * G0-04: the page a customer opens from a shared link. No login. Shows only what is on the
 * invoice PDF (DG-6). Every failure is the same 404. G3-02: also a frozen Statement of Account.
 */
class SharedDocumentController extends Controller
{
    public const LOCALES = ['ms', 'en'];

    public function __construct(
        private readonly DocumentShareService $shares,
        private readonly PayNowService $payNow,
    ) {}

    public function show(Request $request, string $token): Response
    {
        ['share' => $share, 'document' => $invoice] = $this->resolveOr404($token);

        $this->shares->recordView($share);

        if ($invoice instanceof CustomerStatement) {
            return $this->showStatement($request, $token, $share, $invoice);
        }
        if ($invoice instanceof DemandLetter) {
            return $this->showDemandLetter($request, $token, $share, $invoice);
        }

        $locale = $this->locale($request, $invoice);

        $props = TenantContext::run($share->tenant, function () use ($invoice, $share) {
            $invoice->loadMissing(['customer', 'items']);
            $tenant = $share->tenant;

            return [
                'company' => [
                    'name' => $tenant->name,
                    'logo_url' => $tenant->logo_path ? $tenant->logo_url : null,
                    'address' => $tenant->address,
                    'phone' => $tenant->phone,
                    'email' => $tenant->email,
                ],
                'invoice' => [
                    'number' => $invoice->number,
                    'date' => $invoice->date?->toDateString(),
                    'due_date' => $invoice->due_date?->toDateString(),
                    'status' => $this->displayStatus($invoice),
                    'customer_name' => $invoice->customer?->company_name ?: $invoice->customer?->name,
                    'subtotal' => (float) $invoice->subtotal,
                    'discount_amount' => (float) $invoice->discount_amount,
                    'tax_amount' => (float) $invoice->tax_amount,
                    'shipping_amount' => (float) $invoice->shipping_amount,
                    'total' => (float) $invoice->total,
                    'paid_amount' => (float) $invoice->paid_amount + (float) $invoice->credited_amount,
                    'outstanding_amount' => (float) $invoice->outstanding_amount,
                    'items' => $invoice->items->sortBy('sort_order')->values()->map(fn ($item) => [
                        'description' => $item->description,
                        'quantity' => (float) $item->quantity,
                        'unit' => $item->unit,
                        'unit_price' => (float) $item->unit_price,
                        'total' => (float) $item->total,
                    ]),
                ],
                'payment_accounts' => BankAccount::forDocuments($invoice->tenant_id)->map(fn ($a) => [
                    'bank_name' => $a->bank_name,
                    'holder' => $a->account_holder_name ?: $tenant->name,
                    'account_number' => $a->account_number,
                    'qr_url' => $a->paymentQrUrl(), // G4-06
                    'qr_label' => $a->payment_qr_label,
                ])->values(),
            ];
        });

        // G4-03: Pay now and what happened after the customer came back from CHIP.
        $props += TenantContext::run($share->tenant, fn () => [
            'pay_url' => $this->payNow->accountFor($invoice) ? route('public.documents.pay', ['token' => $token, 'lang' => $locale]) : null,
            'payment_state' => $request->query('payment') === 'error' || $request->query('payment') === 'unavailable'
                ? $request->query('payment')
                : $this->payNow->stateFor($invoice, $request->query('payment')),
        ]);

        return Inertia::render('Public/SharedInvoice', $props + [
            'locale' => $locale,
            'labels' => trans('share', [], $locale),
            'pdf_url' => route('public.documents.pdf', ['token' => $token, 'lang' => $locale]),
            'switch_url' => route('public.documents.show', ['token' => $token, 'lang' => $locale === 'ms' ? 'en' : 'ms']),
        ]);
    }

    /**
     * G4-03: Pay now. Sends the customer to CHIP's checkout for the full outstanding amount (DG-2).
     * Failures come back to the page with ?payment=error|unavailable; nothing is recorded as paid here.
     */
    public function pay(Request $request, string $token): HttpResponse
    {
        ['share' => $share, 'document' => $invoice] = $this->resolveOr404($token);
        abort_unless($invoice instanceof Invoice, 404);
        $locale = $this->locale($request, $invoice);
        $back = fn (string $result) => redirect()->route('public.documents.show', ['token' => $token, 'payment' => $result, 'lang' => $locale]);

        try {
            $paymentRequest = TenantContext::run($share->tenant, fn () => $this->payNow->start($invoice, $share, $token, $locale));
        } catch (\DomainException) {
            return $back('unavailable');
        } catch (ChipException $e) {
            report($e);

            return $back('error');
        }

        return Inertia::location($paymentRequest->checkout_url);
    }

    public function pdf(Request $request, string $token): HttpResponse
    {
        ['share' => $share, 'document' => $invoice] = $this->resolveOr404($token);

        if ($invoice instanceof DemandLetter) {
            // The stored letter, exactly as issued.
            $pdf = TenantContext::run($share->tenant, fn () => app(DemandLetterService::class)->pdfContents($invoice));

            return response($pdf, 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="'.$invoice->filename().'"',
            ]);
        }

        if ($invoice instanceof CustomerStatement) {
            $locale = $request->query('lang');
            $locale = in_array($locale, self::LOCALES, true) ? $locale : $invoice->locale;

            return TenantContext::run($share->tenant, fn () => app(CustomerStatementPdf::class)
                ->make($share->tenant, $invoice->data, $locale)
                ->download(CustomerStatementPdf::filename($invoice->data)));
        }

        // G0-03: the language the page is shown in (?lang), else the customer's document language.
        return TenantContext::run($share->tenant, fn () => app(InvoicePdf::class)->make(
            $invoice,
            $this->payNow->accountFor($invoice) ? route('public.documents.show', $token) : null, // G4-06
            $request->query('lang'),
        )->download(InvoicePdf::filename($invoice)));
    }

    /** G3-02: a frozen Statement of Account. Shows the figures as sent, never live ones. */
    private function showStatement(Request $request, string $token, DocumentShare $share, CustomerStatement $statement): Response
    {
        $tenant = $share->tenant;
        $lang = $request->query('lang');
        $locale = in_array($lang, self::LOCALES, true) ? $lang : $statement->locale;

        return Inertia::render('Public/SharedStatement', [
            'company' => [
                'name' => $tenant->name,
                'logo_url' => $tenant->logo_path ? $tenant->logo_url : null,
                'address' => $tenant->address,
                'phone' => $tenant->phone,
                'email' => $tenant->email,
            ],
            'statement' => collect($statement->data)->only(['format', 'from', 'to', 'generated_at', 'summary', 'lines', 'open_items', 'aging'])
                ->put('customer_name', $statement->data['customer']['name'] ?? null)
                // Internal ids stay out of the public page.
                ->put('lines', array_map(fn ($l) => collect($l)->except('id')->all(), $statement->data['lines'] ?? []))
                ->all(),
            'payment_accounts' => BankAccount::forDocuments($tenant->id)->map(fn ($a) => [
                'bank_name' => $a->bank_name,
                'holder' => $a->account_holder_name ?: $tenant->name,
                'account_number' => $a->account_number,
            ])->values(),
            'locale' => $locale,
            'labels' => trans('statement', [], $locale),
            'pdf_url' => route('public.documents.pdf', ['token' => $token, 'lang' => $locale]),
            'switch_url' => route('public.documents.show', ['token' => $token, 'lang' => $locale === 'ms' ? 'en' : 'ms']),
        ]);
    }

    /** G3-03: a Letter of Demand. The page summarises it; the PDF is the stored letter. */
    private function showDemandLetter(Request $request, string $token, DocumentShare $share, DemandLetter $letter): Response
    {
        $tenant = $share->tenant;
        $lang = $request->query('lang');
        $locale = in_array($lang, self::LOCALES, true) ? $lang : $letter->locale;
        $settled = TenantContext::run($tenant, fn () => app(DemandLetterService::class)->settleCovered($letter->customer_id));
        if ($settled) {
            $letter->refresh();
        }

        return Inertia::render('Public/SharedDemandLetter', [
            'company' => [
                'name' => $tenant->name,
                'logo_url' => $tenant->logo_path ? $tenant->logo_url : null,
                'phone' => $tenant->phone,
                'email' => $tenant->email,
            ],
            'letter' => [
                'number' => $letter->number,
                'issued_on' => $letter->issued_on->toDateString(),
                'deadline_on' => $letter->deadline_on->toDateString(),
                'amount' => (float) $letter->amount,
                'status' => $letter->status,
                'customer_name' => $letter->details['customer']['name'] ?? null,
                'invoices' => array_map(fn ($i) => collect($i)->only(['number', 'date', 'due_date', 'outstanding'])->all(), $letter->invoices),
            ],
            'payment_accounts' => $letter->details['payment_accounts'] ?? [],
            'locale' => $locale,
            'labels' => trans('demand', [], $locale) + ['letter_language' => $letter->locale === 'ms' ? 'Bahasa Melayu' : 'English'],
            'pdf_url' => route('public.documents.pdf', ['token' => $token]),
            'switch_url' => route('public.documents.show', ['token' => $token, 'lang' => $locale === 'ms' ? 'en' : 'ms']),
        ]);
    }

    private function resolveOr404(string $token): array
    {
        return $this->shares->resolve($token) ?? abort(404);
    }

    /** G0-03: ?lang wins; otherwise the customer's document language (no longer always BM). */
    private function locale(Request $request, ?Invoice $invoice = null): string
    {
        $lang = $request->query('lang');
        if (in_array($lang, self::LOCALES, true)) {
            return $lang;
        }

        return $invoice
            ? TenantContext::run($invoice->tenant, fn () => \App\Support\DocumentLocale::for($invoice->customer, $invoice->tenant))
            : \App\Support\DocumentLocale::DEFAULT;
    }

    /** paid / partial / overdue / unpaid, as the customer would describe it. */
    private function displayStatus(Invoice $invoice): string
    {
        if ($invoice->status === 'paid' || (float) $invoice->outstanding_amount <= 0) {
            return 'paid';
        }
        if ($invoice->due_date && $invoice->due_date->endOfDay()->isPast()) {
            return 'overdue';
        }

        return $invoice->status === 'partial' ? 'partial' : 'unpaid';
    }
}
