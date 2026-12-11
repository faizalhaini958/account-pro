<?php

namespace App\Http\Controllers\Sales;

use App\Http\Controllers\Controller;
use App\Models\Receipt;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\ReceiptAllocation;
use App\Models\BankAccount;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Illuminate\Support\Facades\DB;
use App\Services\PostingService;
use App\Services\Posting\Rules\ReceiptPostingRule;
use App\Services\Posting\GLAccountResolver;
use App\Exceptions\DocumentStateException;

class ReceiptController extends Controller
{
    protected PostingService $postingService;
    protected GLAccountResolver $glResolver;

    public function __construct(PostingService $postingService, GLAccountResolver $glResolver)
    {
        $this->postingService = $postingService;
        $this->glResolver = $glResolver;
    }
    public function index()
    {
        $this->authorize('sales.view');

        $receipts = Receipt::with(['customer', 'bankAccount'])
            ->orderBy('date', 'desc')
            ->orderBy('id', 'desc')
            ->paginate(10);

        $customers = Customer::where('is_active', true)->orderBy('name')->get();
        $bankAccounts = BankAccount::where('is_active', true)->orderBy('bank_name')->get();

        return Inertia::render('Sales/Receipts/Index', [
            'receipts' => $receipts,
            'customers' => $customers,
            'bankAccounts' => $bankAccounts,
        ]);
    }

    public function create()
    {
        $this->authorize('sales.create');

        return Inertia::render('Sales/Receipts/Create', [
            'customers' => Customer::where('is_active', true)->orderBy('name')->get(),
            'bankAccounts' => BankAccount::where('is_active', true)->get(),
        ]);
    }

    public function store(Request $request)
    {
        $this->authorize('sales.create');

        $validated = $request->validate([
            'customer_id' => 'required|tenant_exists:customers,id',
            'bank_account_id' => 'required|tenant_exists:bank_accounts,id',
            'date' => 'required|date_format:Y-m-d',
            'reference_number' => 'nullable|string|max:50',
            'payment_method' => 'required|string',
            'amount' => 'required|numeric|min:0.01',
            'notes' => 'nullable|string',
            'evidence' => 'nullable|file|mimes:jpg,jpeg,png,pdf|max:5120',
            'allocations' => 'array',
            'allocations.*.invoice_id' => ['required', \Illuminate\Validation\Rule::exists('invoices', 'id')->where('tenant_id', \App\Services\TenantContext::getTenantId())],
            'allocations.*.amount' => 'required|numeric|min:0.01',
        ]);

        $bankAccount = BankAccount::find($validated['bank_account_id']);
        if (!$bankAccount || !$bankAccount->is_active || !$bankAccount->account_id) {
            return back()->withErrors([
                'bank_account_id' => 'Select an active bank account linked to the chart of accounts.',
            ])->withInput();
        }

        DB::transaction(function () use ($validated, $request) {
            $receipt = Receipt::create([
                // 'tenant_id' => 1,
                'customer_id' => $validated['customer_id'],
                'bank_account_id' => $validated['bank_account_id'],
                'date' => $validated['date'],
                'number' => app(\App\Services\NumberingService::class)->next('receipt'),
                'reference_number' => $validated['reference_number'] ?? null,
                'payment_method' => strtolower(str_replace(' ', '_', $validated['payment_method'])),
                'amount' => $validated['amount'],
                'notes' => $validated['notes'] ?? null,
            ]);

            // P2-07: lock the invoices, check every allocation, then recompute balances (P2-06).
            $allocations = collect($validated['allocations'] ?? []);
            $invoices = Invoice::whereIn('id', $allocations->pluck('invoice_id')->unique())
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            $cents = fn ($v) => (int) round(((float) $v) * 100);
            if ($allocations->sum(fn ($a) => $cents($a['amount'])) > $cents($receipt->amount)) {
                throw new DocumentStateException('Jumlah agihan melebihi jumlah resit. (Allocations exceed the receipt amount.)');
            }

            $perInvoice = $allocations->groupBy('invoice_id')->map(fn ($rows) => $rows->sum(fn ($a) => $cents($a['amount'])));
            foreach ($perInvoice as $invoiceId => $amountCents) {
                $invoice = $invoices->get($invoiceId) ?? throw new DocumentStateException('Invois tidak dijumpai. (Invoice not found.)');

                if (! in_array($invoice->status, ['posted', 'partial'], true)) {
                    throw new DocumentStateException("Invois {$invoice->number} belum dipos, telah dibayar atau telah dibatalkan. (Invoice is not open for payment.)");
                }
                if ((int) $invoice->customer_id !== (int) $receipt->customer_id) {
                    throw new DocumentStateException("Invois {$invoice->number} bukan milik pelanggan ini. (Invoice belongs to another customer.)");
                }
                if ($amountCents > $cents($invoice->outstanding_amount)) {
                    throw new DocumentStateException("Agihan untuk {$invoice->number} melebihi baki tertunggak. (Allocation exceeds the outstanding balance.)");
                }
            }

            foreach ($allocations as $allocation) {
                ReceiptAllocation::create([
                    'receipt_id' => $receipt->id,
                    'invoice_id' => $allocation['invoice_id'],
                    'amount' => $allocation['amount'],
                ]);
            }

            $invoices->each->recalculateBalance();

            // Store the evidence only once every check has passed.
            if ($request->hasFile('evidence')) {
                $receipt->update(['evidence_path' => $request->file('evidence')->store('receipts/' . $receipt->id, 'local')]);
            }

            // GL Posting using PostingService
            $rule = new ReceiptPostingRule($this->glResolver);
            $this->postingService->post($receipt, $rule);
        });

        return redirect()->route('sales.receipts.index')
            ->with('success', 'Receipt recorded successfully.');
    }

    public function show(Receipt $receipt)
    {
        $this->authorize('sales.view');

        return Inertia::render('Sales/Receipts/Show', [
            'receipt' => $receipt->load(['customer', 'bankAccount', 'allocations.invoice', 'voidedByUser:id,name', 'creator:id,name']),
        ]);
    }

    public function evidence(Receipt $receipt)
    {
        $this->authorize('sales.view');
        abort_unless($receipt->evidence_path && \Illuminate\Support\Facades\Storage::disk('local')->exists($receipt->evidence_path), 404);

        return \Illuminate\Support\Facades\Storage::disk('local')->download($receipt->evidence_path);
    }

    public function pdf(Receipt $receipt)
    {
        $this->authorize('sales.view');

        $receipt->load(['customer', 'tenant', 'allocations.invoice']);

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('pdf.receipt', [
            'receipt' => $receipt,
            'tenant' => $receipt->tenant,
        ]);

        return $pdf->download('receipt-' . $receipt->number . '.pdf');
    }

    /**
     * Void a receipt (decision D4: receipts are never deleted). The receipt, its
     * allocations and its evidence file are kept for the audit trail; the GL entry
     * is reversed and each allocated invoice gets its balance back.
     */
    public function void(Request $request, Receipt $receipt)
    {
        $this->authorize('sales.approve');

        $validated = $request->validate([
            'reason' => 'required|string|max:500',
        ]);

        DB::transaction(function () use ($receipt, $validated) {
            $receipt = Receipt::whereKey($receipt->id)->lockForUpdate()->firstOrFail();

            if ($receipt->isVoid()) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'reason' => 'Resit ini telah dibatalkan. (This receipt is already void.)',
                ]);
            }

            // Reverse the receipt's GL posting (keep the original posted; the reversal cancels it).
            $journalEntry = \App\Models\JournalEntry::where('reference_type', Receipt::class)
                ->where('reference_id', $receipt->id)
                ->where('status', 'posted')
                ->where('is_system_generated', true)
                ->where('reference_number', 'not like', 'REV-%')
                ->first();

            if ($journalEntry) {
                $this->postingService->reverse($journalEntry, 'Void Receipt #' . $receipt->number, false);
            }

            $receipt->update([
                'status' => 'void',
                'voided_at' => now(),
                'voided_by' => auth()->id(),
                'void_reason' => $validated['reason'],
            ]);

            // Give the money back to each allocated invoice (P2-06: void receipts no longer count).
            Invoice::whereIn('id', $receipt->allocations->pluck('invoice_id')->unique())
                ->orderBy('id')->lockForUpdate()->get()
                ->each->recalculateBalance();
        });

        return back()->with('success', 'Resit telah dibatalkan. (Receipt voided.)');
    }

    public function getOutstandingInvoices(Customer $customer)
    {
        $invoices = Invoice::where('customer_id', $customer->id)
            ->whereIn('status', ['posted', 'partial', 'overdue'])
            ->where('outstanding_amount', '>', 0)
            ->orderBy('due_date')
            ->get();

        return response()->json($invoices);
    }
}
