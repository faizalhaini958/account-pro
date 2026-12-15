<?php

namespace App\Http\Controllers\Purchase;

use App\Exceptions\DocumentStateException;
use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\PurchaseInvoice;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Services\NumberingService;
use App\Services\Posting\GLAccountResolver;
use App\Services\Posting\Rules\PaymentPostingRule;
use App\Services\PostingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class SupplierPaymentController extends Controller
{
    protected $numberingService;

    public function __construct(NumberingService $numberingService)
    {
        $this->numberingService = $numberingService;
    }

    public function index(Request $request)
    {
        $this->authorize('purchases.view');

        $prefillInvoice = $request->integer('invoice')
            ? PurchaseInvoice::whereIn('status', ['posted', 'partial'])
                ->where('outstanding_amount', '>', 0)
                ->find($request->integer('invoice'))
            : null;

        $payments = SupplierPayment::with(['supplier', 'bankAccount', 'allocations.purchaseInvoice'])
            ->orderByDesc('date')
            ->paginate(10);

        $payments->getCollection()->each(function (SupplierPayment $payment) {
            $bills = $payment->allocations->unique('purchase_invoice_id')->pluck('purchaseInvoice')->filter();
            $payment->bill_balance_due = $bills->isEmpty()
                ? null
                : round($bills->sum(fn (PurchaseInvoice $bill) => (float) $bill->outstanding_amount), 2);
        });

        $suppliers = Supplier::where(function ($query) use ($prefillInvoice) {
            $query->where('is_active', true);
            if ($prefillInvoice) {
                $query->orWhere('id', $prefillInvoice->supplier_id);
            }
        })->orderBy('name')->get();
        $bankAccounts = BankAccount::where('is_active', true)->orderBy('bank_name')->get();

        return Inertia::render('Purchase/Payments/Index', [
            'payments' => $payments,
            'suppliers' => $suppliers,
            'bankAccounts' => $bankAccounts,
            'paymentPrefill' => $prefillInvoice ? [
                'invoice_id' => $prefillInvoice->id,
                'supplier_id' => $prefillInvoice->supplier_id,
                'amount' => (float) $prefillInvoice->outstanding_amount,
            ] : null,
        ]);
    }

    public function store(Request $request, PostingService $postingService, GLAccountResolver $glResolver)
    {
        $this->authorize('purchases.create');

        $validated = $request->validate([
            'supplier_id' => 'required|tenant_exists:suppliers,id',
            'bank_account_id' => 'required|tenant_exists:bank_accounts,id',
            'date' => 'required|date_format:Y-m-d',
            'reference_number' => 'required|string|max:50',
            'amount' => 'required|numeric|min:0.01',
            'notes' => 'nullable|string',
            'payment_method' => 'required|string',
            'allocations' => 'nullable|array',
            'allocations.*.invoice_id' => ['required', \Illuminate\Validation\Rule::exists('purchase_invoices', 'id')->where('tenant_id', \App\Services\TenantContext::getTenantId())],
            'allocations.*.amount' => 'required|numeric|min:0.01',
        ]);

        DB::transaction(function () use ($validated, $postingService, $glResolver) {
            $payment = SupplierPayment::create([
                'number' => $this->numberingService->next('supplier_payment'),
                'supplier_id' => $validated['supplier_id'],
                'bank_account_id' => $validated['bank_account_id'],
                'date' => $validated['date'],
                'reference_number' => $validated['reference_number'],
                'amount' => $validated['amount'],
                'notes' => $validated['notes'] ?? null,
                'payment_method' => $validated['payment_method'],
            ]);

            // P2-10: same guards as customer receipts (P2-07).
            $allocations = collect($validated['allocations'] ?? []);
            $invoices = PurchaseInvoice::whereIn('id', $allocations->pluck('invoice_id')->unique())
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            $cents = fn ($v) => (int) round(((float) $v) * 100);
            if ($allocations->sum(fn ($a) => $cents($a['amount'])) > $cents($payment->amount)) {
                throw new DocumentStateException('Jumlah agihan melebihi jumlah bayaran. (Allocations exceed the payment amount.)');
            }

            foreach ($allocations->groupBy('invoice_id') as $invoiceId => $rows) {
                $invoice = $invoices->get($invoiceId) ?? throw new DocumentStateException('Bil tidak dijumpai. (Bill not found.)');
                if (! in_array($invoice->status, ['posted', 'partial'], true)) {
                    throw new DocumentStateException("Bil {$invoice->number} belum dipos, telah dibayar atau dibatalkan. (Bill is not open for payment.)");
                }
                if ((int) $invoice->supplier_id !== (int) $payment->supplier_id) {
                    throw new DocumentStateException("Bil {$invoice->number} bukan milik pembekal ini. (Bill belongs to another supplier.)");
                }
                if ($rows->sum(fn ($a) => $cents($a['amount'])) > $cents($invoice->outstanding_amount)) {
                    throw new DocumentStateException("Agihan untuk {$invoice->number} melebihi baki tertunggak. (Allocation exceeds the outstanding balance.)");
                }
            }

            foreach ($allocations as $allocation) {
                $payment->allocations()->create([
                    'purchase_invoice_id' => $allocation['invoice_id'],
                    'amount' => $allocation['amount'],
                ]);
            }

            $postingService->post($payment, new PaymentPostingRule($glResolver));
            $invoices->each->recalculateBalance();
        });

        return redirect()->route('purchase.payments.index')
            ->with('success', 'Payment recorded successfully.');
    }

    public function show(SupplierPayment $supplierPayment)
    {
        $this->authorize('purchases.view');

        $supplierPayment->load(['allocations.purchaseInvoice', 'supplier', 'bankAccount']);

        return Inertia::render('Purchase/Payments/Show', [
            'payment' => $supplierPayment,
        ]);
    }

    public function destroy(SupplierPayment $supplierPayment, PostingService $postingService)
    {
        $this->authorize('purchases.delete');

        DB::transaction(function () use ($supplierPayment, $postingService) {
            $payment = SupplierPayment::whereKey($supplierPayment->id)->lockForUpdate()->firstOrFail();

            $entry = \App\Models\JournalEntry::where('reference_type', SupplierPayment::class)
                ->where('reference_id', $payment->id)
                ->where('status', 'posted')
                ->where('reference_number', 'not like', 'REV-%')
                ->first();
            if ($entry) {
                $postingService->reverse($entry, 'Delete Payment #'.$payment->number, false);
            }

            $invoiceIds = $payment->allocations()->pluck('purchase_invoice_id')->unique();
            $payment->delete(); // soft delete: its allocations stop counting

            PurchaseInvoice::whereIn('id', $invoiceIds)->orderBy('id')->lockForUpdate()->get()->each->recalculateBalance();
        });

        return redirect()->route('purchase.payments.index')
            ->with('success', 'Payment deleted and allocations reversed.');
    }

    public function pdf(SupplierPayment $supplierPayment)
    {
        $this->authorize('purchases.view');

        $supplierPayment->load(['allocations.purchaseInvoice', 'supplier', 'bankAccount', 'tenant']);

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('pdf.payment-voucher', [
            'payment' => $supplierPayment,
            'tenant' => $supplierPayment->tenant,
        ]);

        return $pdf->download('payment-voucher-'.$supplierPayment->voucher_number.'.pdf');
    }
}
