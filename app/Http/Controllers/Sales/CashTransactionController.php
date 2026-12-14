<?php

namespace App\Http\Controllers\Sales;

use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\CashTransaction;
use App\Models\Customer;
use App\Models\ExpenseCategory;
use App\Models\Product;
use App\Models\Supplier;
use App\Services\ExpenseCategoryDefaults;
use App\Services\Posting\Rules\CashTransactionPostingRule;
use App\Services\PostingService;
use App\Services\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

class CashTransactionController extends Controller
{
    /**
     * Display a listing of cash transactions.
     */
    public function index(Request $request)
    {
        $this->authorize('sales.view');
        app(ExpenseCategoryDefaults::class)->ensureForCurrentTenant();

        $query = CashTransaction::with(['customer', 'supplier', 'expenseCategory', 'bankAccount', 'product'])
            ->orderBy('date', 'desc')
            ->orderBy('id', 'desc');

        // Filter by type if specified
        if ($request->has('type') && in_array($request->type, ['cash_sale', 'cash_expense'])) {
            $query->where('type', $request->type);
        }

        // Search functionality
        if ($request->has('search') && $request->search) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('number', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%")
                    ->orWhere('reference_number', 'like', "%{$search}%");
            });
        }

        $transactions = $query->paginate(15)->withQueryString();

        // Summary statistics
        $summary = [
            'total_sales' => CashTransaction::cashSales()->whereIn('status', ['draft', 'posted'])->sum('total'),
            'total_expenses' => CashTransaction::cashExpenses()->whereIn('status', ['draft', 'posted'])->sum('total'),
            'today_sales' => CashTransaction::cashSales()->whereIn('status', ['draft', 'posted'])->whereDate('date', today())->sum('total'),
            'today_expenses' => CashTransaction::cashExpenses()->whereIn('status', ['draft', 'posted'])->whereDate('date', today())->sum('total'),
        ];

        return Inertia::render('Sales/CashTransactions/Index', [
            'transactions' => $transactions,
            'summary' => $summary,
            'filters' => $request->only(['type', 'search']),
            'customers' => Customer::where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'suppliers' => Supplier::where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'products' => Product::where('is_active', true)->orderBy('name')->get(['id', 'name', 'retail_price', 'sst_applicable']),
            'expenseCategories' => ExpenseCategory::where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'bankAccounts' => BankAccount::where('is_active', true)->orderBy('bank_name')->get(['id', 'bank_name', 'name', 'account_number']),
            // The company's SST rate (Settings), applied to products marked SST-applicable.
            'sstRate' => (float) (TenantContext::getTenant()?->sst_rate ?? 0),
        ]);
    }

    /**
     * Store a newly created cash transaction.
     */
    public function store(Request $request)
    {
        $this->authorize('sales.create');

        $validated = $request->validate([
            'type' => 'required|in:cash_sale,cash_expense',
            'date' => 'required|date_format:Y-m-d',
            'description' => 'required|string|max:255',
            'amount' => 'required|numeric|min:0.01',
            'tax_amount' => 'nullable|numeric|min:0',
            'payment_method' => 'required|in:cash,bank_transfer,cheque,credit_card,e_wallet',
            'bank_account_id' => 'nullable|required_unless:payment_method,cash|tenant_exists:bank_accounts,id',
            'reference_number' => 'nullable|string|max:100',
            'notes' => 'nullable|string',
            'receipt' => 'nullable|file|mimes:jpg,jpeg,png,pdf|max:5120', // 5MB max
            // For cash sales
            'customer_id' => 'nullable|tenant_exists:customers,id',
            'product_id' => 'nullable|tenant_exists:products,id',
            'quantity' => 'nullable|numeric|min:0.01',
            // For cash expenses
            'supplier_id' => 'nullable|tenant_exists:suppliers,id',
            'expense_category_id' => 'nullable|tenant_exists:expense_categories,id',
        ], [
            'bank_account_id.required_unless' => 'Select the bank account for a non-cash payment method.',
        ]);

        $transaction = DB::transaction(function () use ($validated, $request) {
            $taxAmount = $validated['tax_amount'] ?? 0;
            $total = $validated['amount'] + $taxAmount;

            // Generate transaction number
            $number = app(\App\Services\NumberingService::class)->next($validated['type']); // cash_sale | cash_expense

            $transactionData = [
                'number' => $number,
                'type' => $validated['type'],
                'date' => $validated['date'],
                'description' => $validated['description'],
                'amount' => $validated['amount'],
                'tax_amount' => $taxAmount,
                'total' => $total,
                'payment_method' => $validated['payment_method'],
                'bank_account_id' => $validated['bank_account_id'] ?? null,
                'reference_number' => $validated['reference_number'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'status' => 'draft',
            ];

            // Add type-specific fields
            if ($validated['type'] === 'cash_sale') {
                $transactionData['customer_id'] = $validated['customer_id'] ?? null;
                $transactionData['product_id'] = $validated['product_id'] ?? null;
                $transactionData['quantity'] = ! empty($validated['product_id']) ? ($validated['quantity'] ?? 1) : null;
            } else {
                $transactionData['supplier_id'] = $validated['supplier_id'] ?? null;
                $transactionData['expense_category_id'] = $validated['expense_category_id'] ?? null;
            }

            $transaction = CashTransaction::create($transactionData);

            // Handle receipt upload
            if ($request->hasFile('receipt')) {
                $file = $request->file('receipt');
                $filename = $file->getClientOriginalName();
                $path = $file->store('cash-transactions/'.$transaction->id, 'public');

                $transaction->update([
                    'receipt_path' => $path,
                    'receipt_filename' => $filename,
                ]);
            }

            return $transaction;
        });

        $typeLabel = $validated['type'] === 'cash_sale' ? 'Cash sale' : 'Cash expense';

        return redirect()->route('sales.cash-transactions.index')
            ->with('success', "{$typeLabel} saved for review. Confirm it to include it in the totals.");
    }

    /**
     * Display the specified cash transaction.
     */
    public function show(CashTransaction $cashTransaction)
    {
        $this->authorize('sales.view');

        $cashTransaction->load(['customer', 'supplier', 'expenseCategory', 'bankAccount', 'product', 'journalEntry.lines.account']);

        return Inertia::render('Sales/CashTransactions/Show', [
            'transaction' => $cashTransaction,
        ]);
    }

    /**
     * Display a receipt through the authenticated, tenant-scoped application route.
     */
    public function receipt(CashTransaction $cashTransaction)
    {
        $this->authorize('sales.view');

        abort_unless(
            $cashTransaction->receipt_path && Storage::disk('public')->exists($cashTransaction->receipt_path),
            404
        );

        return Storage::disk('public')->response(
            $cashTransaction->receipt_path,
            $cashTransaction->receipt_filename ?: basename($cashTransaction->receipt_path)
        );
    }

    /**
     * Update the specified cash transaction.
     */
    public function update(Request $request, CashTransaction $cashTransaction)
    {
        $this->authorize('sales.edit');

        if ($cashTransaction->status === 'posted') {
            return back()->with('error', 'Cannot edit a posted transaction.');
        }

        $validated = $request->validate([
            'date' => 'required|date_format:Y-m-d',
            'description' => 'required|string|max:255',
            'amount' => 'required|numeric|min:0.01',
            'tax_amount' => 'nullable|numeric|min:0',
            'payment_method' => 'required|in:cash,bank_transfer,cheque,credit_card,e_wallet',
            'bank_account_id' => 'nullable|required_unless:payment_method,cash|tenant_exists:bank_accounts,id',
            'reference_number' => 'nullable|string|max:100',
            'notes' => 'nullable|string',
            'receipt' => 'nullable|file|mimes:jpg,jpeg,png,pdf|max:5120',
            'customer_id' => 'nullable|tenant_exists:customers,id',
            'product_id' => 'nullable|tenant_exists:products,id',
            'quantity' => 'nullable|numeric|min:0.01',
            'supplier_id' => 'nullable|tenant_exists:suppliers,id',
            'expense_category_id' => 'nullable|tenant_exists:expense_categories,id',
        ], [
            'bank_account_id.required_unless' => 'Select the bank account for a non-cash payment method.',
        ]);

        DB::transaction(function () use ($validated, $request, $cashTransaction) {
            $taxAmount = $validated['tax_amount'] ?? 0;
            $total = $validated['amount'] + $taxAmount;

            $cashTransaction->update([
                'date' => $validated['date'],
                'description' => $validated['description'],
                'amount' => $validated['amount'],
                'tax_amount' => $taxAmount,
                'total' => $total,
                'payment_method' => $validated['payment_method'],
                'bank_account_id' => $validated['bank_account_id'] ?? null,
                'reference_number' => $validated['reference_number'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'customer_id' => $validated['customer_id'] ?? null,
                'product_id' => $validated['product_id'] ?? null,
                'quantity' => ! empty($validated['product_id']) ? ($validated['quantity'] ?? 1) : null,
                'supplier_id' => $validated['supplier_id'] ?? null,
                'expense_category_id' => $validated['expense_category_id'] ?? null,
            ]);

            // Handle receipt upload
            if ($request->hasFile('receipt')) {
                // Delete old receipt if exists
                if ($cashTransaction->receipt_path) {
                    Storage::disk('public')->delete($cashTransaction->receipt_path);
                }

                $file = $request->file('receipt');
                $filename = $file->getClientOriginalName();
                $path = $file->store('cash-transactions/'.$cashTransaction->id, 'public');

                $cashTransaction->update([
                    'receipt_path' => $path,
                    'receipt_filename' => $filename,
                ]);
            }
        });

        return back()->with('success', 'Transaction updated successfully.');
    }

    /**
     * Remove the specified cash transaction.
     */
    public function destroy(CashTransaction $cashTransaction)
    {
        $this->authorize('sales.delete');

        if ($cashTransaction->status === 'posted') {
            return back()->with('error', 'Cannot delete a posted transaction.');
        }

        // Delete uploaded receipt if exists
        if ($cashTransaction->receipt_path) {
            Storage::disk('public')->delete($cashTransaction->receipt_path);
        }

        $cashTransaction->delete();

        return redirect()->route('sales.cash-transactions.index')
            ->with('success', 'Transaction deleted successfully.');
    }

    /**
     * Upload or replace receipt for a transaction.
     */
    public function uploadReceipt(Request $request, CashTransaction $cashTransaction)
    {
        $this->authorize('sales.edit');

        $request->validate([
            'receipt' => 'required|file|mimes:jpg,jpeg,png,pdf|max:5120',
        ]);

        // Delete old receipt if exists
        if ($cashTransaction->receipt_path) {
            Storage::disk('public')->delete($cashTransaction->receipt_path);
        }

        $file = $request->file('receipt');
        $filename = $file->getClientOriginalName();
        $path = $file->store('cash-transactions/'.$cashTransaction->id, 'public');

        $cashTransaction->update([
            'receipt_path' => $path,
            'receipt_filename' => $filename,
        ]);

        return back()->with('success', 'Receipt uploaded successfully.');
    }

    /**
     * Remove receipt from a transaction.
     */
    public function removeReceipt(CashTransaction $cashTransaction)
    {
        $this->authorize('sales.edit');

        if ($cashTransaction->receipt_path) {
            Storage::disk('public')->delete($cashTransaction->receipt_path);
            $cashTransaction->update([
                'receipt_path' => null,
                'receipt_filename' => null,
            ]);
        }

        return back()->with('success', 'Receipt removed successfully.');
    }

    /**
     * Post a cash transaction (create journal entries).
     */
    public function post(CashTransaction $cashTransaction, PostingService $postingService, CashTransactionPostingRule $rule)
    {
        $this->authorize('sales.edit');

        try {
            DB::transaction(function () use ($cashTransaction, $postingService, $rule) {
                $transaction = CashTransaction::whereKey($cashTransaction->id)->lockForUpdate()->firstOrFail();
                if ($transaction->status !== 'draft' || $transaction->journal_entry_id) {
                    throw new \RuntimeException('Only an unposted draft transaction can be posted.');
                }

                $transaction->load(['bankAccount', 'expenseCategory']);

                // A cash sale of a stock product takes the units out of stock at FIFO cost
                // and posts Dr COGS / Cr Inventory in the same entry (no negative stock, D8).
                $product = $transaction->isCashSale() && $transaction->product_id
                    ? \App\Models\Product::whereKey($transaction->product_id)->lockForUpdate()->first()
                    : null;
                if ($product && $product->type === 'product' && $product->track_inventory) {
                    $qty = (float) ($transaction->quantity ?: 1);
                    if ($qty > (float) $product->current_stock) {
                        throw new \App\Exceptions\DocumentStateException("Stok tidak mencukupi untuk {$product->name}: baki stok {$product->current_stock}, diperlukan {$qty}.");
                    }
                    $out = app(\App\Services\InventoryService::class)->stockOut($product, $qty, 'Cash Sale #'.$transaction->number, 'sale', $transaction);
                    $rule->withCostOfSales([[
                        'cogs_account_id' => $product->cogs_account_id,
                        'inventory_account_id' => $product->inventory_account_id,
                        'amount' => (float) $out['cogs'],
                    ]]);
                }

                $entry = $postingService->post($transaction, $rule);
                $transaction->update(['status' => 'posted', 'journal_entry_id' => $entry->id]);
            });
        } catch (\RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Transaction confirmed and included in the totals.');
    }

    /**
     * Void a cash transaction.
     */
    public function void(CashTransaction $cashTransaction, PostingService $postingService)
    {
        $this->authorize('sales.edit');

        try {
            DB::transaction(function () use ($cashTransaction, $postingService) {
                $transaction = CashTransaction::whereKey($cashTransaction->id)->lockForUpdate()->firstOrFail();
                if ($transaction->status === 'void') {
                    throw new \RuntimeException('Transaction is already voided.');
                }

                if ($transaction->status === 'posted' && $transaction->journalEntry) {
                    $postingService->reverse($transaction->journalEntry, 'Cash transaction voided', false);
                }
                if ($transaction->status === 'posted') {
                    $inventory = app(\App\Services\InventoryService::class);
                    foreach ($inventory->movementsFor($transaction) as $movement) {
                        $inventory->reverseMovement($movement, 'Void Cash Sale #'.$transaction->number);
                    }
                }
                $transaction->update(['status' => 'void']);
            });
        } catch (\RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Transaction voided successfully.');
    }
}
