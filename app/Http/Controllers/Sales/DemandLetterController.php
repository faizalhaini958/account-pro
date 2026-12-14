<?php

namespace App\Http\Controllers\Sales;

use App\Http\Controllers\Controller;
use App\Mail\DemandLetterMail;
use App\Models\Customer;
use App\Models\DemandLetter;
use App\Models\DocumentDelivery;
use App\Services\Sales\CustomerStatementBuilder;
use App\Services\Sales\DemandLetterService;
use App\Services\Sharing\DocumentShareService;
use App\Services\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * G3-03: Letters of Demand. Issuing, sending and withdrawing need sales.approve (D9). The PDF is
 * stored at issue and always served from storage.
 */
class DemandLetterController extends Controller
{
    public function __construct(
        private readonly DemandLetterService $letters,
        private readonly DocumentShareService $shares,
    ) {}

    public function index(Request $request): Response
    {
        $status = $request->query('status');

        return Inertia::render('Sales/DemandLetters/Index', [
            'letters' => DemandLetter::with('customer:id,name')
                ->when(in_array($status, [DemandLetter::STATUS_ISSUED, DemandLetter::STATUS_SETTLED, DemandLetter::STATUS_WITHDRAWN], true), fn ($q) => $q->where('status', $status))
                ->latest('id')
                ->paginate(25)
                ->withQueryString()
                ->through(fn (DemandLetter $l) => [
                    'id' => $l->id,
                    'number' => $l->number,
                    'customer' => $l->customer?->name,
                    'customer_id' => $l->customer_id,
                    'issued_on' => $l->issued_on->toDateString(),
                    'deadline_on' => $l->deadline_on->toDateString(),
                    'amount' => (float) $l->amount,
                    'status' => $l->status,
                ]),
            'filters' => ['status' => $status],
        ]);
    }

    public function create(Customer $customer): Response
    {
        $this->authorize('sales.approve');
        $tenant = TenantContext::getTenant();

        return Inertia::render('Sales/DemandLetters/Create', [
            'customer' => [
                'id' => $customer->id,
                'name' => $customer->name,
                'email' => $customer->email,
                'in_dispute' => (bool) $customer->in_dispute,
                'address' => CustomerStatementBuilder::customerDetails($customer)['address'],
            ],
            'check' => $this->letters->check($customer),
            'defaults' => [
                'deadline_days' => DemandLetterService::DEFAULT_DEADLINE_DAYS,
                'min_deadline_days' => DemandLetterService::MIN_DEADLINE_DAYS,
                'max_deadline_days' => DemandLetterService::MAX_DEADLINE_DAYS,
                'min_days_overdue' => DemandLetterService::minDaysOverdue(),
                'locale' => \App\Support\DocumentLocale::for($customer), // G0-03
                'signatory_name' => $tenant->signature_name ?: auth()->user()->name,
                'has_signature' => (bool) $tenant->signature_path,
            ],
        ]);
    }

    public function store(Request $request, Customer $customer): RedirectResponse
    {
        $this->authorize('sales.approve');

        $validated = $request->validate([
            'invoice_ids' => 'required|array|min:1',
            'invoice_ids.*' => 'integer',
            'deadline_days' => 'required|integer|min:'.DemandLetterService::MIN_DEADLINE_DAYS.'|max:'.DemandLetterService::MAX_DEADLINE_DAYS,
            'locale' => 'required|in:'.implode(',', CustomerStatementBuilder::LOCALES),
            'interest_rate' => 'nullable|required_with:interest_basis|numeric|gt:0|max:100',
            'interest_basis' => 'nullable|required_with:interest_rate|string|max:200',
            'signatory_name' => 'required|string|max:120',
            'signatory_title' => 'nullable|string|max:120',
            'use_signature' => 'boolean',
        ]);

        $letter = $this->letters->issue($customer, $validated);

        return redirect()->route('sales.demand-letters.show', $letter)
            ->with('success', "Surat Tuntutan {$letter->number} dikeluarkan. (Letter of Demand issued.)");
    }

    public function show(DemandLetter $demandLetter): Response
    {
        $this->letters->settleCovered($demandLetter->customer_id);
        $demandLetter->refresh()->load(['customer:id,name,email', 'issuer:id,name']);
        $tenant = TenantContext::getTenant();

        $replace = [
            'number' => $demandLetter->number,
            'company' => $tenant->name,
            'amount' => 'RM '.number_format((float) $demandLetter->amount, 2),
            'deadline' => $demandLetter->deadline_on->format('d/m/Y'),
        ];

        return Inertia::render('Sales/DemandLetters/Show', [
            'letter' => [
                'id' => $demandLetter->id,
                'number' => $demandLetter->number,
                'customer' => ['id' => $demandLetter->customer_id, 'name' => $demandLetter->customer?->name, 'email' => $demandLetter->customer?->email],
                'issued_on' => $demandLetter->issued_on->toDateString(),
                'deadline_on' => $demandLetter->deadline_on->toDateString(),
                'amount' => (float) $demandLetter->amount,
                'invoices' => $demandLetter->invoices,
                'locale' => $demandLetter->locale,
                'status' => $demandLetter->status,
                'issued_by' => $demandLetter->issuer?->name,
                'settled_at' => $demandLetter->settled_at?->toIso8601String(),
                'withdrawn_at' => $demandLetter->withdrawn_at?->toIso8601String(),
                'withdraw_reason' => $demandLetter->withdraw_reason,
                'interest' => $demandLetter->details['interest'] ?? null,
            ],
            'emailDefaults' => [
                'subject' => __('demand.email_subject', $replace, $demandLetter->locale),
                'body' => __('demand.email_body', $replace, $demandLetter->locale),
            ],
            'deliveries' => self::deliveries($demandLetter),
        ]);
    }

    public function pdf(DemandLetter $demandLetter): HttpResponse
    {
        return response($this->letters->pdfContents($demandLetter), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$demandLetter->filename().'"',
        ]);
    }

    public function email(Request $request, DemandLetter $demandLetter): RedirectResponse
    {
        $this->authorize('sales.approve');
        $this->ensureOpen($demandLetter);

        $validated = $request->validate([
            'to' => 'required|email:rfc|max:255',
            'cc' => 'nullable|email:rfc|max:255',
            'subject' => 'required|string|max:200',
            'body' => 'required|string|max:5000',
        ]);

        DB::transaction(function () use ($demandLetter, $validated) {
            ['share' => $share, 'url' => $url] = $this->shares->create($demandLetter);
            $delivery = $this->logDelivery($demandLetter, DocumentDelivery::CHANNEL_EMAIL, DocumentDelivery::STATUS_QUEUED, $validated['to'], $share->id, [
                'cc' => $validated['cc'] ?? null,
                'subject' => $validated['subject'],
            ]);

            $mail = Mail::to($validated['to']);
            if (! empty($validated['cc'])) {
                $mail->cc($validated['cc']);
            }
            $mail->locale($demandLetter->locale)->queue(new DemandLetterMail($demandLetter, $validated['subject'], $validated['body'], $url, $delivery->id));
        });

        return back()->with('success', "Surat dihantar ke {$validated['to']}. (Letter queued for sending.)");
    }

    public function link(DemandLetter $demandLetter): JsonResponse
    {
        $this->authorize('sales.approve');
        $this->ensureOpen($demandLetter);

        $url = DB::transaction(function () use ($demandLetter) {
            ['share' => $share, 'url' => $url] = $this->shares->create($demandLetter);
            $this->logDelivery($demandLetter, DocumentDelivery::CHANNEL_LINK, DocumentDelivery::STATUS_SENT, null, $share->id);

            return $url;
        });

        return response()->json(['url' => $url]);
    }

    /** "Print for registered post (A.R. card)": logs it; the page then opens the PDF. */
    public function printed(DemandLetter $demandLetter): JsonResponse
    {
        $this->authorize('sales.approve');
        $this->ensureOpen($demandLetter);

        $this->logDelivery($demandLetter, 'print', DocumentDelivery::STATUS_SENT, null, null);

        return response()->json(['pdf_url' => route('sales.demand-letters.pdf', $demandLetter)]);
    }

    public function withdraw(Request $request, DemandLetter $demandLetter): RedirectResponse
    {
        $this->authorize('sales.approve');
        $validated = $request->validate(['reason' => 'required|string|max:500']);

        $this->letters->withdraw($demandLetter, $validated['reason']);

        // Links stop working once the letter is withdrawn (DocumentShareService::isShareable).
        return back()->with('success', 'Surat ditarik balik. (Letter withdrawn.)');
    }

    /** Marks a customer as in dispute (no demand letters) or clears it. */
    public function dispute(Request $request, Customer $customer): RedirectResponse
    {
        $this->authorize('sales.edit');
        $validated = $request->validate([
            'in_dispute' => 'required|boolean',
            'note' => 'nullable|string|max:500',
        ]);

        $customer->update([
            'in_dispute' => $validated['in_dispute'],
            'dispute_note' => $validated['in_dispute'] ? ($validated['note'] ?? null) : null,
        ]);

        return back()->with('success', $validated['in_dispute']
            ? 'Pelanggan ditanda dalam pertikaian. (Customer marked as in dispute.)'
            : 'Tanda pertikaian dibuang. (Dispute cleared.)');
    }

    public static function deliveries(DemandLetter $letter): array
    {
        return DocumentDelivery::where('deliverable_type', $letter->getMorphClass())
            ->where('deliverable_id', $letter->id)
            ->with(['sender:id,name', 'share:id,view_count,first_viewed_at'])
            ->latest('id')
            ->get()
            ->map(fn (DocumentDelivery $d) => [
                'id' => $d->id,
                'channel' => $d->channel,
                'recipient' => $d->recipient,
                'status' => $d->status,
                'sent_by' => $d->sender?->name,
                'created_at' => $d->created_at?->toIso8601String(),
                'sent_at' => $d->sent_at?->toIso8601String(),
                'error' => $d->status === DocumentDelivery::STATUS_FAILED ? $d->error : null,
                'link_views' => $d->share?->view_count ?? 0,
                'link_first_viewed_at' => $d->share?->first_viewed_at?->toIso8601String(),
            ])
            ->all();
    }

    private function ensureOpen(DemandLetter $letter): void
    {
        abort_if($letter->status === DemandLetter::STATUS_WITHDRAWN, 422, 'This letter was withdrawn.');
    }

    private function logDelivery(DemandLetter $letter, string $channel, string $status, ?string $recipient, ?int $shareId, array $meta = []): DocumentDelivery
    {
        return DocumentDelivery::create([
            'tenant_id' => $letter->tenant_id,
            'deliverable_type' => $letter->getMorphClass(),
            'deliverable_id' => $letter->id,
            'channel' => $channel,
            'purpose' => DemandLetter::DELIVERY_PURPOSE,
            'recipient' => $recipient,
            'share_id' => $shareId,
            'sent_by' => auth()->id(),
            'status' => $status,
            'sent_at' => $status === DocumentDelivery::STATUS_SENT ? now() : null,
            'meta' => array_filter($meta + ['customer_id' => $letter->customer_id], fn ($v) => $v !== null) ?: null,
        ]);
    }
}
