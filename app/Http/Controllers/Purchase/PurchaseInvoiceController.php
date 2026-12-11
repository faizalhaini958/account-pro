<?php

namespace App\Http\Controllers\Purchase;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\PurchaseInvoice;
use App\Models\Supplier;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Illuminate\Support\Facades\DB;
use App\Services\InventoryService;
use App\Exceptions\DocumentStateException;
use App\Services\Posting\GLAccountResolver;
use App\Services\Posting\Rules\PurchaseInvoicePostingRule;
use App\Services\PostingService;

class PurchaseInvoiceController extends Controller
{
    protected InventoryService $inventoryService;
    protected \App\Services\NumberingService $numberingService;

    public function __construct(InventoryService $inventoryService, \App\Services\NumberingService $numberingService)
    {
        $this->inventoryService = $inventoryService;
        $this->numberingService = $numberingService;
    }
    public function index()
    {
        $this->authorize('purchases.view');

        $invoices = PurchaseInvoice::with('supplier')
            ->orderByDesc('date')
            ->paginate(10);

        $suppliers = Supplier::where('is_active', true)->orderBy('name')->get();
        $products = Product::where('is_active', true)->orderBy('name')->get();

        return Inertia::render('Purchase/Invoices/Index', [
            'invoices' => $invoices,
            'suppliers' => $suppliers,
            'products' => $products,
        ]);
    }

    public function create()
    {
        $this->authorize('purchases.create');

        $suppliers = Supplier::where('is_active', true)->orderBy('name')->get();
        $products = Product::where('is_active', true)->orderBy('name')->get();

        return Inertia::render('Purchase/Invoices/Create', [
            'suppliers' => $suppliers,
            'products' => $products,
        ]);
    }

    public function store(Request $request)
    {
        $this->authorize('purchases.create');

        $validated = $request->validate([
            'supplier_id' => 'required|tenant_exists:suppliers,id',
            'date' => 'required|date_format:Y-m-d',
            'due_date' => 'required|date_format:Y-m-d|after_or_equal:date',
            'reference_number' => 'required|string|max:50',
            'notes' => 'nullable|string',
            'terms' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'nullable|tenant_exists:products,id',
            'items.*.description' => 'required|string',
            'items.*.quantity' => 'required|numeric|min:0.01',
            'items.*.unit_price' => 'required|numeric|min:0',
            'items.*.tax_percent' => 'nullable|numeric|min:0',
            'items.*.track_inventory' => 'boolean',
        ]);

        DB::transaction(function () use ($validated) {
            $subtotal = 0;
            $taxAmount = 0;
            $total = 0;

            // Calculate totals from items to be safe
            $itemsData = [];
            foreach ($validated['items'] as $item) {
                $lineTotal = round($item['quantity'] * $item['unit_price'], 2);
                $lineTax = 0;
                if (!empty($item['tax_percent'])) {
                    $lineTax = round($lineTotal * ($item['tax_percent'] / 100), 2);
                }
                $lineGrandTotal = $lineTotal + $lineTax;

                $subtotal += $lineTotal;
                $taxAmount += $lineTax;
                $total += $lineGrandTotal;

                $itemsData[] = array_merge($item, [
                    'total' => $lineGrandTotal,
                    'tax_amount' => $lineTax,
                    'unit' => 'unit', // Helper or default
                ]);
            }

            $invoice = PurchaseInvoice::create([
                // 'tenant_id' => 1,
                'supplier_id' => $validated['supplier_id'],
                'date' => $validated['date'],
                'due_date' => $validated['due_date'],
                'number' => $this->numberingService->next('purchase_invoice'),
                'supplier_invoice_number' => $validated['reference_number'],
                'notes' => $validated['notes'] ?? null,
                'terms' => $validated['terms'] ?? null,
                'subtotal' => $subtotal,
                'tax_amount' => $taxAmount,
                'total' => $total,
                'outstanding_amount' => $total, // Initially unpaid
                'status' => 'draft',
            ]);

            $invoice->items()->createMany($itemsData);
        });

        return redirect()->route('purchase.invoices.index')
            ->with('success', 'Purchase Invoice created successfully.');
    }

    /**
     * Posted / partly paid invoices of a supplier that still have a balance,
     * for allocating a supplier payment (purchase.suppliers.outstanding-invoices).
     */
    public function getOutstanding(Supplier $supplier): \Illuminate\Http\JsonResponse
    {
        $this->authorize('purchases.view');

        $invoices = PurchaseInvoice::where('supplier_id', $supplier->id)
            ->whereIn('status', ['posted', 'partial'])
            ->where('outstanding_amount', '>', 0)
            ->orderBy('due_date')
            ->orderBy('date')
            ->get(['id', 'number', 'supplier_invoice_number', 'date', 'due_date', 'total', 'outstanding_amount'])
            ->map(fn (PurchaseInvoice $invoice) => [
                'id' => $invoice->id,
                'number' => $invoice->number,
                // The payment form labels this column "reference"; show our number plus the supplier's.
                'reference_number' => $invoice->supplier_invoice_number
                    ? "{$invoice->number} ({$invoice->supplier_invoice_number})"
                    : $invoice->number,
                'date' => $invoice->date?->format('Y-m-d'),
                'due_date' => $invoice->due_date?->format('Y-m-d'),
                'total' => $invoice->total,
                'outstanding_amount' => $invoice->outstanding_amount,
            ]);

        return response()->json($invoices);
    }

    public function edit(PurchaseInvoice $purchaseInvoice)
    {
        $this->authorize('purchases.edit');

        // Must use load with callback or string
        $purchaseInvoice->load(['items', 'supplier']);

        $suppliers = Supplier::where('is_active', true)->orderBy('name')->get();
        $products = Product::where('is_active', true)->orderBy('name')->get();

        return Inertia::render('Purchase/Invoices/Edit', [
            'invoice' => $purchaseInvoice,
            'suppliers' => $suppliers,
            'products' => $products,
        ]);
    }

    public function update(Request $request, PurchaseInvoice $purchaseInvoice)
    {
        $this->authorize('purchases.edit');

        if ($purchaseInvoice->status !== 'draft') {
            return redirect()->back()->with('error', 'Only draft invoices can be edited.');
        }

        $validated = $request->validate([
            'supplier_id' => 'required|tenant_exists:suppliers,id',
            'date' => 'required|date_format:Y-m-d',
            'due_date' => 'required|date_format:Y-m-d|after_or_equal:date',
            'reference_number' => 'required|string|max:50',
            'notes' => 'nullable|string',
            'terms' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'nullable|tenant_exists:products,id',
            'items.*.description' => 'required|string',
            'items.*.quantity' => 'required|numeric|min:0.01',
            'items.*.unit_price' => 'required|numeric|min:0',
            'items.*.tax_percent' => 'nullable|numeric|min:0',
            'items.*.track_inventory' => 'boolean',
        ]);

        DB::transaction(function () use ($validated, $purchaseInvoice) {
            $subtotal = 0;
            $taxAmount = 0;
            $total = 0;

            // Delete old items
            $purchaseInvoice->items()->delete();

            // Calculate totals from items to be safe
            $itemsData = [];
            foreach ($validated['items'] as $item) {
                $lineTotal = round($item['quantity'] * $item['unit_price'], 2);
                $lineTax = 0;
                if (!empty($item['tax_percent'])) {
                    $lineTax = round($lineTotal * ($item['tax_percent'] / 100), 2);
                }
                $lineGrandTotal = $lineTotal + $lineTax;

                $subtotal += $lineTotal;
                $taxAmount += $lineTax;
                $total += $lineGrandTotal;

                $itemsData[] = array_merge($item, [
                    'total' => $lineGrandTotal,
                    'tax_amount' => $lineTax,
                    'unit' => 'unit',
                ]);
            }

            $purchaseInvoice->update([
                'supplier_id' => $validated['supplier_id'],
                'date' => $validated['date'],
                'due_date' => $validated['due_date'],
                'supplier_invoice_number' => $validated['reference_number'],
                'notes' => $validated['notes'] ?? null,
                'terms' => $validated['terms'] ?? null,
                'subtotal' => $subtotal,
                'tax_amount' => $taxAmount,
                'total' => $total,
                'outstanding_amount' => $total - $purchaseInvoice->paid_amount, // Re-calculate outstanding
            ]);

            $purchaseInvoice->items()->createMany($itemsData);
        });

        return redirect()->route('purchase.invoices.index')
            ->with('success', 'Purchase Invoice updated successfully.');
    }

    public function destroy(PurchaseInvoice $purchaseInvoice)
    {
        $this->authorize('purchases.delete');

        if ($purchaseInvoice->status !== 'draft') {
            return redirect()->back()->with('error', 'Only draft invoices can be deleted.');
        }

        $purchaseInvoice->delete();

        return redirect()->route('purchase.invoices.index')
            ->with('success', 'Purchase Invoice deleted successfully.');
    }

    public function markAsPosted(PurchaseInvoice $purchaseInvoice, PostingService $postingService, GLAccountResolver $glResolver)
    {
        $this->authorize('purchases.approve');

        // P2-09: one transaction, lock and re-check, GL + stock + status together.
        DB::transaction(function () use ($purchaseInvoice, $postingService, $glResolver) {
            $invoice = PurchaseInvoice::whereKey($purchaseInvoice->id)->lockForUpdate()->firstOrFail();

            if ($invoice->status !== 'draft') {
                throw new DocumentStateException('Hanya bil draf boleh dipos. (Only draft purchase invoices can be posted.)');
            }

            $invoice->load('items.product');
            foreach ($invoice->items as $item) {
                $product = $item->product;
                if ($product && $product->type === 'product' && $product->track_inventory && (float) $item->quantity > 0) {
                    // D2: non-claimable SST is part of the unit cost.
                    $this->inventoryService->stockIn(
                        $product,
                        (float) $item->quantity,
                        (float) $item->total / (float) $item->quantity,
                        'Purchase Invoice #' . $invoice->number,
                        'purchase',
                        $invoice,
                    );
                }
            }

            $invoice->update(['status' => 'posted', 'posted_at' => now()]);
            $postingService->post($invoice, new PurchaseInvoicePostingRule($glResolver));
            $invoice->recalculateBalance();
        });

        return redirect()->back()->with('success', 'Purchase Invoice posted successfully.');
    }

    public function markAsVoid(PurchaseInvoice $purchaseInvoice, PostingService $postingService)
    {
        $this->authorize('purchases.approve');

        DB::transaction(function () use ($purchaseInvoice, $postingService) {
            $invoice = PurchaseInvoice::whereKey($purchaseInvoice->id)->lockForUpdate()->firstOrFail();

            if ($invoice->status !== 'posted' || (float) $invoice->paid_amount > 0) {
                throw new DocumentStateException(
                    'Hanya bil yang dipos tanpa bayaran boleh dibatalkan. (Only posted purchase invoices without payments can be voided.)'
                );
            }

            // Stock first: refuses (D8) if the units were already sold.
            foreach ($this->inventoryService->movementsFor($invoice, ['Purchase Invoice #' . $invoice->number]) as $movement) {
                $this->inventoryService->reverseMovement($movement, 'Void Purchase Invoice #' . $invoice->number);
            }

            $entry = \App\Models\JournalEntry::where('reference_type', PurchaseInvoice::class)
                ->where('reference_id', $invoice->id)
                ->where('status', 'posted')
                ->where('reference_number', 'not like', 'REV-%')
                ->first();
            if ($entry) {
                $postingService->reverse($entry, 'Void Purchase Invoice #' . $invoice->number, false);
            }

            $invoice->update(['status' => 'void']);
            $invoice->recalculateBalance();
        });

        return redirect()->back()->with('success', 'Purchase Invoice voided successfully.');
    }
}
