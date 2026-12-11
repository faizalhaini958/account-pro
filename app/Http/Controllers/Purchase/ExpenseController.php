<?php

namespace App\Http\Controllers\Purchase;

use App\Exceptions\DocumentStateException;
use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\JournalEntry;
use App\Models\Supplier;
use App\Services\ExpenseCategoryDefaults;
use App\Services\Posting\Rules\ExpensePostingRule;
use App\Services\PostingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class ExpenseController extends Controller
{
    /** Fields that change the expense's journal entry. */
    private const LEDGER_FIELDS = ['date', 'amount', 'expense_category_id', 'bank_account_id', 'payment_method'];

    protected \App\Services\NumberingService $numberingService;

    public function __construct(\App\Services\NumberingService $numberingService)
    {
        $this->numberingService = $numberingService;
    }
    public function index()
    {
        $this->authorize('purchases.view');
        app(ExpenseCategoryDefaults::class)->ensureForCurrentTenant();

        $expenses = Expense::with(['category', 'supplier', 'bankAccount'])
            ->orderByDesc('date')
            ->paginate(10);

        $categories = ExpenseCategory::where('is_active', true)->orderBy('name')->get();
        $suppliers = Supplier::where('is_active', true)->orderBy('name')->get();
        $bankAccounts = BankAccount::where('is_active', true)->orderBy('bank_name')->get();

        return Inertia::render('Purchase/Expenses/Index', [
            'expenses' => $expenses,
            'categories' => $categories,
            'suppliers' => $suppliers,
            'bankAccounts' => $bankAccounts,
        ]);
    }

    public function create()
    {
        $this->authorize('purchases.create');
        app(ExpenseCategoryDefaults::class)->ensureForCurrentTenant();

        $categories = ExpenseCategory::where('is_active', true)->orderBy('name')->get();
        $suppliers = Supplier::where('is_active', true)->orderBy('name')->get();
        $bankAccounts = BankAccount::where('is_active', true)->orderBy('bank_name')->get();

        return Inertia::render('Purchase/Expenses/Create', [
            'categories' => $categories,
            'suppliers' => $suppliers,
            'bankAccounts' => $bankAccounts,
        ]);
    }

    public function store(Request $request)
    {
        $this->authorize('purchases.create');

        // Sanitize inputs before validation
        $inputs = $request->all();
        if (isset($inputs['supplier_id']) && $inputs['supplier_id'] === '0') {
            $inputs['supplier_id'] = null;
        }
        if (isset($inputs['bank_account_id']) && $inputs['bank_account_id'] === '0') {
            $inputs['bank_account_id'] = null;
        }
        $request->merge($inputs);

        $validated = $request->validate([
            'date' => 'required|date_format:Y-m-d',
            'expense_category_id' => 'required|tenant_exists:expense_categories,id',
            'amount' => 'required|numeric|min:0.01',
            'tax_amount' => 'nullable|numeric|min:0',
            'reference_number' => 'nullable|string|max:50',
            'description' => 'required|string',
            'supplier_id' => 'nullable|tenant_exists:suppliers,id',
            // The credit side of the journal entry: a bank account, or Cash in Hand for cash.
            'bank_account_id' => 'nullable|required_unless:payment_method,cash,Cash|tenant_exists:bank_accounts,id',
            'payment_method' => 'nullable|string|max:50',
            'attachment_file' => 'nullable|file|mimes:jpg,jpeg,png,pdf|max:5120',
        ], [
            'bank_account_id.required_unless' => 'Sila pilih akaun bank, atau pilih kaedah bayaran Tunai. (Select the bank account, or choose the Cash payment method.)',
        ]);
        unset($validated['attachment_file']);

        // Sanitization handled before validation
        // if (isset($validated['supplier_id']) && $validated['supplier_id'] === '0') {
        //     $validated['supplier_id'] = null;
        // }

        // if (isset($validated['bank_account_id']) && $validated['bank_account_id'] === '0') {
        //     $validated['bank_account_id'] = null;
        // }

        // `amount` is the gross amount: SST on expenses is not claimable (D2) and there is no tax column.
        unset($validated['tax_amount']);

        // D7: one step — the expense is saved as posted and its journal entry written in the same transaction.
        $expense = DB::transaction(function () use ($validated) {
            $expense = Expense::create([
                ...$validated,
                'number' => $this->numberingService->next('expense'),
                'status' => 'posted',
            ]);

            $this->postToLedger($expense);

            return $expense;
        });

        if ($request->hasFile('attachment_file')) {
            $expense->update(['attachment' => $request->file('attachment_file')->store('expenses/' . $expense->id, 'local')]);
        }

        return redirect()->route('purchase.expenses.index')
            ->with('success', 'Expense recorded successfully.');
    }

    public function edit(Expense $expense)
    {
        $this->authorize('purchases.edit');

        if ($expense->status === 'void') {
            return redirect()->route('purchase.expenses.index')
                ->with('error', 'Perbelanjaan yang dibatalkan tidak boleh disunting. (A void expense cannot be edited.)');
        }

        app(ExpenseCategoryDefaults::class)->ensureForCurrentTenant();

        $categories = ExpenseCategory::where('is_active', true)->orderBy('name')->get();
        $suppliers = Supplier::where('is_active', true)->orderBy('name')->get();
        $bankAccounts = BankAccount::where('is_active', true)->orderBy('bank_name')->get();

        return Inertia::render('Purchase/Expenses/Edit', [
            'expense' => $expense,
            'categories' => $categories,
            'suppliers' => $suppliers,
            'bankAccounts' => $bankAccounts,
        ]);
    }

    public function update(Request $request, Expense $expense)
    {
        $this->authorize('purchases.edit');

        // Sanitize inputs before validation
        $inputs = $request->all();
        if (isset($inputs['supplier_id']) && $inputs['supplier_id'] === '0') {
            $inputs['supplier_id'] = null;
        }
        if (isset($inputs['bank_account_id']) && $inputs['bank_account_id'] === '0') {
            $inputs['bank_account_id'] = null;
        }
        $request->merge($inputs);

        $validated = $request->validate([
            'date' => 'required|date_format:Y-m-d',
            'expense_category_id' => 'required|tenant_exists:expense_categories,id',
            'amount' => 'required|numeric|min:0.01',
            'tax_amount' => 'nullable|numeric|min:0',
            'reference_number' => 'nullable|string|max:50',
            'description' => 'required|string',
            'supplier_id' => 'nullable|tenant_exists:suppliers,id',
            // The credit side of the journal entry: a bank account, or Cash in Hand for cash.
            'bank_account_id' => 'nullable|required_unless:payment_method,cash,Cash|tenant_exists:bank_accounts,id',
            'payment_method' => 'nullable|string|max:50',
            'attachment_file' => 'nullable|file|mimes:jpg,jpeg,png,pdf|max:5120',
        ], [
            'bank_account_id.required_unless' => 'Sila pilih akaun bank, atau pilih kaedah bayaran Tunai. (Select the bank account, or choose the Cash payment method.)',
        ]);
        unset($validated['attachment_file']);

        // Sanitization handled before validation
        // if (isset($validated['supplier_id']) && $validated['supplier_id'] === '0') {
        //     $validated['supplier_id'] = null;
        // }

        // if (isset($validated['bank_account_id']) && $validated['bank_account_id'] === '0') {
        //     $validated['bank_account_id'] = null;
        // }

        unset($validated['tax_amount']);

        // Posted expense: lock, reverse the old entry, update, post the new one — all or nothing.
        $expense = DB::transaction(function () use ($expense, $validated) {
            $expense = Expense::whereKey($expense->id)->lockForUpdate()->firstOrFail();

            if ($expense->status === 'void') {
                throw new DocumentStateException('Perbelanjaan yang dibatalkan tidak boleh disunting. (A void expense cannot be edited.)');
            }

            $expense->fill($validated);

            // Repost only when the ledger is affected (or the expense has no entry yet);
            // a new description, reference, payee or attachment leaves the entry alone.
            $repost = $expense->status === 'posted'
                && (! $expense->journal_entry_id || $expense->isDirty(self::LEDGER_FIELDS));

            if ($repost) {
                $this->reverseEntry($expense, 'Edit Expense #'.$expense->number, true);
                $expense->journal_entry_id = null;
            }

            $expense->save();

            if ($repost) {
                $this->postToLedger($expense);
            }

            return $expense;
        });

        if ($request->hasFile('attachment_file')) {
            $oldAttachment = $expense->attachment;
            $expense->update(['attachment' => $request->file('attachment_file')->store('expenses/' . $expense->id, 'local')]);
            if ($oldAttachment) {
                \Illuminate\Support\Facades\Storage::disk('local')->delete($oldAttachment);
            }
        }

        return redirect()->route('purchase.expenses.index')
            ->with('success', 'Expense updated successfully.');
    }

    public function destroy(Expense $expense)
    {
        $this->authorize('purchases.delete');

        // D7: "delete" voids — the record and its attachment stay, the journal entry is reversed.
        DB::transaction(function () use ($expense) {
            $expense = Expense::whereKey($expense->id)->lockForUpdate()->firstOrFail();

            if ($expense->status === 'void') {
                throw new DocumentStateException('Perbelanjaan ini telah dibatalkan. (This expense is already void.)');
            }

            if ($expense->status === 'posted') {
                $this->reverseEntry($expense, 'Void Expense #'.$expense->number, false);
            }

            $expense->update(['status' => 'void']);
        });

        return redirect()->route('purchase.expenses.index')
            ->with('success', 'Perbelanjaan telah dibatalkan. (Expense voided.)');
    }

    /** Post the expense (Dr category account / Cr bank or cash) and link the entry. Call inside a transaction. */
    private function postToLedger(Expense $expense): void
    {
        $expense->load(['category', 'bankAccount']);
        $entry = app(PostingService::class)->post($expense, app(ExpensePostingRule::class));
        $expense->update(['journal_entry_id' => $entry->id]);
    }

    /**
     * Reverse the expense's current journal entry, if it has one. The original stays
     * posted; the reversal cancels it. For an edit the reversal is dated on the original
     * entry's date so the corrected period shows only the new amount.
     */
    private function reverseEntry(Expense $expense, string $reason, bool $inOriginalPeriod): void
    {
        $entry = $expense->journal_entry_id
            ? JournalEntry::with('lines')->whereKey($expense->journal_entry_id)->where('status', 'posted')->first()
            : null;

        if (! $entry) {
            return; // legacy expense saved before P2-11 without a journal entry
        }

        $reversal = app(PostingService::class)->reverse($entry, $reason, false);

        if ($inOriginalPeriod) {
            $reversal->update(['date' => $entry->date]);
        }
    }

    public function attachment(Expense $expense)
    {
        $this->authorize('purchases.view');
        abort_unless($expense->attachment && \Illuminate\Support\Facades\Storage::disk('local')->exists($expense->attachment), 404);

        return \Illuminate\Support\Facades\Storage::disk('local')->download($expense->attachment);
    }
}
