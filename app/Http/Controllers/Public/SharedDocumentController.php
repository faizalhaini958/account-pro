<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\Invoice;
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
 * invoice PDF (DG-6). Every failure is the same 404.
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

        $locale = $this->locale($request);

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
        $locale = $this->locale($request);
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

    public function pdf(string $token): HttpResponse
    {
        ['share' => $share, 'document' => $invoice] = $this->resolveOr404($token);

        return TenantContext::run($share->tenant, fn () => app(InvoicePdf::class)->make(
            $invoice,
            $this->payNow->accountFor($invoice) ? route('public.documents.show', $token) : null, // G4-06
        )->download(InvoicePdf::filename($invoice)));
    }

    private function resolveOr404(string $token): array
    {
        return $this->shares->resolve($token) ?? abort(404);
    }

    private function locale(Request $request): string
    {
        $lang = $request->query('lang');

        return in_array($lang, self::LOCALES, true) ? $lang : 'ms';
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
