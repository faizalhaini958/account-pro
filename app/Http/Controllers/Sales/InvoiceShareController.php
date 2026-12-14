<?php

namespace App\Http\Controllers\Sales;

use App\Http\Controllers\Controller;
use App\Models\DocumentDelivery;
use App\Models\DocumentShare;
use App\Models\Invoice;
use App\Services\Sharing\DocumentShareService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;

/** G0-04: create and revoke customer links for an invoice (signed-in users). */
class InvoiceShareController extends Controller
{
    public function __construct(private readonly DocumentShareService $shares) {}

    /** Creates a new link and returns it once. */
    public function store(Invoice $invoice): JsonResponse
    {
        $this->authorize('sales.create');

        if (! $this->shares->isShareable($invoice)) {
            return response()->json([
                'message' => 'Hanya invois yang telah dipos boleh dikongsi. (Only posted invoices can be shared.)',
            ], 422);
        }

        ['share' => $share, 'url' => $url] = $this->shares->create($invoice);

        // G0-05: a created link counts as a delivery (the user copies it to the customer).
        DocumentDelivery::create([
            'tenant_id' => $invoice->tenant_id,
            'deliverable_type' => $invoice->getMorphClass(),
            'deliverable_id' => $invoice->id,
            'channel' => DocumentDelivery::CHANNEL_LINK,
            'purpose' => DocumentDelivery::PURPOSE_INVOICE,
            'share_id' => $share->id,
            'sent_by' => auth()->id(),
            'status' => DocumentDelivery::STATUS_SENT,
            'sent_at' => now(),
        ]);

        return response()->json([
            'url' => $url,
            'expires_at' => $share->expires_at->toIso8601String(),
            'shares' => self::listFor($invoice),
        ], 201);
    }

    public function destroy(Invoice $invoice, DocumentShare $share): RedirectResponse
    {
        $this->authorize('sales.create');

        abort_unless(
            $share->shareable_type === $invoice->getMorphClass() && (int) $share->shareable_id === (int) $invoice->id,
            404
        );

        $this->shares->revoke($share);

        return back()->with('success', 'Pautan dibatalkan. (Link revoked.)');
    }

    /** Links for the invoice page, newest first. Tokens are never stored, so never listed. */
    public static function listFor(Invoice $invoice): array
    {
        return DocumentShare::where('shareable_type', $invoice->getMorphClass())
            ->where('shareable_id', $invoice->id)
            ->with('creator:id,name')
            ->latest('id')
            ->limit(20)
            ->get()
            ->map(fn (DocumentShare $s) => [
                'id' => $s->id,
                'created_at' => $s->created_at?->toIso8601String(),
                'created_by' => $s->creator?->name,
                'expires_at' => $s->expires_at->toIso8601String(),
                'revoked_at' => $s->revoked_at?->toIso8601String(),
                'active' => $s->isActive(),
                'view_count' => $s->view_count,
                'first_viewed_at' => $s->first_viewed_at?->toIso8601String(),
                'last_viewed_at' => $s->last_viewed_at?->toIso8601String(),
            ])
            ->all();
    }
}
