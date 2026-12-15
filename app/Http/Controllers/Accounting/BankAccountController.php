<?php

namespace App\Http\Controllers\Accounting;

use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\ChartOfAccount;
use App\Services\BankReconciliationService;
use App\Services\OpeningBalanceService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class BankAccountController extends Controller
{
    protected BankReconciliationService $reconciliationService;

    public function __construct(BankReconciliationService $reconciliationService)
    {
        $this->reconciliationService = $reconciliationService;
    }

    public function index()
    {
        $this->authorize('accounting.view');

        $bankAccounts = BankAccount::with('chartOfAccount')->get()->map(function ($account) {
            $balance = $this->reconciliationService->getBalance($account);

            return [
                'id' => $account->id,
                'name' => $account->name,
                'account_number' => $account->account_number,
                'bank_name' => $account->bank_name,
                'chart_of_account' => $account->chartOfAccount,
                'balance' => $balance,
                'is_active' => $account->is_active,
                'show_on_documents' => $account->show_on_documents,
            ];
        });

        $chartOfAccounts = ChartOfAccount::selectable()->where('type', 'asset')
            ->where('code', 'like', '11%') // Bank accounts typically start with 11
            ->orderBy('code')
            ->get();

        return Inertia::render('Accounting/BankAccounts/Index', [
            'bankAccounts' => $bankAccounts,
            'chartOfAccounts' => $chartOfAccounts,
        ]);
    }

    public function store(Request $request)
    {
        $this->authorize('accounting.create');

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'account_number' => 'required|string|max:50',
            'bank_name' => 'required|string|max:255',
            'chart_of_account_id' => 'required|tenant_exists:chart_of_accounts,id',
            'opening_balance' => 'nullable|numeric|between:-9999999999999.99,9999999999999.99',
            'is_active' => 'boolean',
            'show_on_documents' => 'boolean',
            'account_holder_name' => 'nullable|string|max:150',
        ]);

        $opening = $validated['opening_balance'] ?? 0;
        $this->guardOpeningBalance((int) $validated['chart_of_account_id'], $opening);

        app(OpeningBalanceService::class)->rebuildAfter(function () use ($validated, $opening) {
            BankAccount::create([
                'name' => $validated['name'],
                'bank_name' => $validated['bank_name'],
                'account_number' => $validated['account_number'],
                'account_id' => $validated['chart_of_account_id'],
                'opening_balance' => $opening,
                'is_active' => $validated['is_active'] ?? true,
                'show_on_documents' => $validated['show_on_documents'] ?? false,
                'account_holder_name' => $validated['account_holder_name'] ?? null,
            ]);

            return ! OpeningBalanceService::isZero($opening);
        });

        return redirect()->route('accounting.bank-accounts.index')
            ->with('success', 'Bank account created successfully.');
    }

    public function edit(BankAccount $bankAccount)
    {
        $this->authorize('accounting.edit');

        $chartOfAccounts = ChartOfAccount::selectable($bankAccount->account_id)->where('type', 'asset')
            ->where('code', 'like', '11%')
            ->orderBy('code')
            ->get();

        return Inertia::render('Accounting/BankAccounts/Edit', [
            'bankAccount' => $bankAccount->load('chartOfAccount'),
            'paymentQrUrl' => $bankAccount->paymentQrUrl(), // G4-06
            'chartOfAccounts' => $chartOfAccounts,
        ]);
    }

    /**
     * G4-06: upload the payment QR the bank gave the company (e.g. DuitNow QR). Printed as uploaded
     * beside this account on invoices and the public invoice page when the account is "Print on
     * invoices". PNG/JPG only (what DomPDF prints), up to 2 MB.
     */
    public function uploadQr(Request $request, BankAccount $bankAccount)
    {
        $this->authorize('accounting.edit');

        $validated = $request->validate([
            'qr' => 'required|file|mimes:png,jpg,jpeg|mimetypes:image/png,image/jpeg|max:2048|dimensions:min_width=150,min_height=150,max_width=4000,max_height=4000',
            'label' => 'nullable|string|max:60',
        ]);

        $disk = \Illuminate\Support\Facades\Storage::disk('public');
        $old = $bankAccount->payment_qr_path;
        $path = $request->file('qr')->store('payment-qr/'.$bankAccount->tenant_id, 'public');

        $bankAccount->update(['payment_qr_path' => $path, 'payment_qr_label' => $validated['label'] ?? null]);
        if ($old && $old !== $path) {
            $disk->delete($old);
        }

        return back()->with('success', 'Kod QR bayaran disimpan. (Payment QR saved.)');
    }

    public function removeQr(BankAccount $bankAccount)
    {
        $this->authorize('accounting.edit');

        if ($bankAccount->payment_qr_path) {
            \Illuminate\Support\Facades\Storage::disk('public')->delete($bankAccount->payment_qr_path);
        }
        $bankAccount->update(['payment_qr_path' => null, 'payment_qr_label' => null]);

        return back()->with('success', 'Kod QR bayaran dibuang. (Payment QR removed.)');
    }

    public function update(Request $request, BankAccount $bankAccount)
    {
        $this->authorize('accounting.edit');

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'account_number' => 'required|string|max:50',
            'bank_name' => 'required|string|max:255',
            'chart_of_account_id' => 'required|tenant_exists:chart_of_accounts,id',
            'opening_balance' => 'nullable|numeric|between:-9999999999999.99,9999999999999.99',
            'is_active' => 'boolean',
            'show_on_documents' => 'boolean',
            'account_holder_name' => 'nullable|string|max:150',
        ]);

        // Older clients do not send the field: keep the stored opening balance.
        $opening = array_key_exists('opening_balance', $validated)
            ? ($validated['opening_balance'] ?? 0)
            : $bankAccount->opening_balance;
        $this->guardOpeningBalance((int) $validated['chart_of_account_id'], $opening, $bankAccount);

        app(OpeningBalanceService::class)->rebuildAfter(function () use ($bankAccount, $validated, $opening) {
            $bankAccount = BankAccount::lockForUpdate()->findOrFail($bankAccount->id);
            $bankAccount->update([
                'name' => $validated['name'],
                'bank_name' => $validated['bank_name'],
                'account_number' => $validated['account_number'],
                'account_id' => $validated['chart_of_account_id'],
                'opening_balance' => $opening,
                'is_active' => $validated['is_active'] ?? true,
                // Older clients do not send these: keep what is stored.
                'show_on_documents' => $validated['show_on_documents'] ?? $bankAccount->show_on_documents,
                'account_holder_name' => array_key_exists('account_holder_name', $validated)
                    ? $validated['account_holder_name']
                    : $bankAccount->account_holder_name,
            ]);

            return $bankAccount->wasChanged('opening_balance')
                || ($bankAccount->wasChanged('account_id') && ! OpeningBalanceService::isZero($bankAccount->opening_balance));
        });

        return redirect()->route('accounting.bank-accounts.index')
            ->with('success', 'Bank account updated successfully.');
    }

    public function destroy(BankAccount $bankAccount)
    {
        $this->authorize('accounting.delete');

        // Documents keep pointing at the account after a delete, but it would vanish from
        // every picker and from reconciliation: an account in use is deactivated instead.
        if ($usage = $this->usage($bankAccount)) {
            return back()->with('error', "Akaun bank ini digunakan ({$usage}) dan tidak boleh dipadam. Nyahaktifkan akaun ini sebagai ganti. "
                ."(This bank account is used by {$usage} and cannot be deleted. Deactivate it instead.)");
        }

        app(OpeningBalanceService::class)->rebuildAfter(function () use ($bankAccount) {
            $bankAccount->delete();

            // Its opening balance leaves the opening entry with it.
            return ! OpeningBalanceService::isZero($bankAccount->opening_balance);
        });

        return redirect()->route('accounting.bank-accounts.index')
            ->with('success', 'Bank account deleted successfully.');
    }

    /** Tables whose rows name a bank account, with the label used in the message. */
    private const USED_BY = [
        'receipts' => 'receipts',
        'supplier_payments' => 'supplier payments',
        'payment_vouchers' => 'payment vouchers',
        'expenses' => 'expenses',
        'cash_transactions' => 'cash transactions',
        'cash_transaction_payments' => 'credit payments',
        'bank_statements' => 'bank statements',
        'bank_reconciliations' => 'bank reconciliations',
    ];

    /**
     * What uses this bank account, e.g. "3 receipts, 1 expenses"; null when nothing does.
     */
    private function usage(BankAccount $bankAccount): ?string
    {
        $parts = [];
        foreach (self::USED_BY as $table => $label) {
            $query = \DB::table($table)
                ->where('tenant_id', $bankAccount->tenant_id)
                ->where('bank_account_id', $bankAccount->id);
            if (\Schema::hasColumn($table, 'deleted_at')) {
                $query->whereNull('deleted_at');
            }
            if ($count = $query->count()) {
                $parts[] = "{$count} {$label}";
            }
        }

        return $parts ? implode(', ', $parts) : null;
    }

    /**
     * A GL account takes its opening either from its bank accounts or from its own CoA
     * field, never both (that would count it twice).
     *
     * @throws ValidationException
     */
    private function guardOpeningBalance(int $accountId, mixed $opening, ?BankAccount $current = null): void
    {
        if (OpeningBalanceService::isZero($opening)) {
            return;
        }

        // Unchanged legacy values do not block saving the rest of the form.
        if ($current && (int) $current->account_id === $accountId
            && OpeningBalanceService::cents($current->opening_balance) === OpeningBalanceService::cents($opening)) {
            return;
        }

        $account = ChartOfAccount::find($accountId);
        if ($account && ! OpeningBalanceService::isZero($account->opening_balance)) {
            throw ValidationException::withMessages([
                'opening_balance' => "Akaun GL {$account->code} sudah mempunyai baki pembukaan dalam Carta Akaun. Kosongkan baki itu dahulu. "
                    ."(GL account {$account->code} already has an opening balance in the Chart of Accounts. Clear it there first.)",
            ]);
        }
    }

    /**
     * Bank reconciliation worksheet: tick the lines that appear on the statement.
     */
    public function reconciliation(BankAccount $bankAccount, Request $request)
    {
        $this->authorize('accounting.view');

        $date = $request->input('statement_date', $request->input('up_to_date'));
        $request->validate(['statement_date' => 'nullable|date_format:Y-m-d', 'up_to_date' => 'nullable|date_format:Y-m-d']);

        return Inertia::render('Accounting/BankAccounts/Reconciliation', [
            'bankAccount' => $bankAccount->load('chartOfAccount'),
            'paymentQrUrl' => $bankAccount->paymentQrUrl(), // G4-06
            'worksheet' => $this->reconciliationService->worksheet($bankAccount, $date ? Carbon::parse($date) : null),
        ]);
    }

    /**
     * Save the ticked lines; with `complete`, finish the reconciliation (difference must be 0).
     */
    public function saveReconciliation(BankAccount $bankAccount, Request $request)
    {
        $this->authorize('accounting.edit');

        $validated = $request->validate([
            'statement_date' => 'required|date_format:Y-m-d',
            'statement_balance' => 'required|numeric|between:-9999999999999.99,9999999999999.99',
            'line_ids' => 'present|array',
            'line_ids.*' => 'integer',
            'complete' => 'boolean',
        ]);

        $reconciliation = $this->reconciliationService->save(
            $bankAccount,
            Carbon::parse($validated['statement_date']),
            (float) $validated['statement_balance'],
            $validated['line_ids'],
            (bool) ($validated['complete'] ?? false),
        );

        return redirect()
            ->route('accounting.bank-accounts.reconciliation', [$bankAccount, 'statement_date' => $validated['statement_date']])
            ->with('success', $reconciliation->status === 'completed'
                ? 'Penyesuaian bank selesai. (Bank reconciliation completed.)'
                : 'Penyesuaian bank disimpan. (Bank reconciliation saved.)');
    }

    /**
     * Reopen the latest completed reconciliation of this account.
     */
    public function reopenReconciliation(BankAccount $bankAccount)
    {
        $this->authorize('accounting.edit');

        $reconciliation = $this->reconciliationService->reopenLatest($bankAccount);

        return redirect()
            ->route('accounting.bank-accounts.reconciliation', [$bankAccount, 'statement_date' => $reconciliation->statement_date->format('Y-m-d')])
            ->with('success', 'Penyesuaian terakhir dibuka semula. (Latest reconciliation reopened.)');
    }

    /**
     * Discard the reconciliation in progress (its ticks are cleared).
     */
    public function discardReconciliation(BankAccount $bankAccount)
    {
        $this->authorize('accounting.edit');

        $this->reconciliationService->discardDraft($bankAccount);

        return redirect()->route('accounting.bank-accounts.reconciliation', $bankAccount)
            ->with('success', 'Penyesuaian yang sedang dibuka telah dibuang. (Reconciliation in progress discarded.)');
    }

    /**
     * Show bank statement
     */
    public function statement(BankAccount $bankAccount, Request $request)
    {
        $startDate = $request->input('start_date')
            ? Carbon::parse($request->input('start_date'))
            : now()->startOfMonth();

        $endDate = $request->input('end_date')
            ? Carbon::parse($request->input('end_date'))
            : now()->endOfMonth();

        $summary = $this->reconciliationService->getStatementSummary($bankAccount, $startDate, $endDate);

        return Inertia::render('Accounting/BankAccounts/Statement', [
            'bankAccount' => $bankAccount->load('chartOfAccount'),
            'paymentQrUrl' => $bankAccount->paymentQrUrl(), // G4-06
            'summary' => $summary,
            'filters' => [
                'start_date' => $startDate->format('Y-m-d'),
                'end_date' => $endDate->format('Y-m-d'),
            ],
        ]);
    }
}
