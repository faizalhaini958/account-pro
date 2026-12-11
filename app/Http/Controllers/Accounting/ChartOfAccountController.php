<?php

namespace App\Http\Controllers\Accounting;

use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\ChartOfAccount;
use App\Services\OpeningBalanceService;
use App\Services\TenantContext;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ChartOfAccountController extends Controller
{
    public function index()
    {
        $this->authorize('accounting.view');

        // Debug tenant context
        \Log::info('COA Index - Tenant Check', [
            'tenant_context_check' => TenantContext::check(),
            'tenant_id' => TenantContext::getTenantId(),
            'user_current_tenant_id' => auth()->user()?->current_tenant_id,
        ]);

        $accounts = ChartOfAccount::with('parent')
            ->orderBy('code')
            ->get()
            ->groupBy('type');

        \Log::info('COA Index - Accounts Count', [
            'count' => $accounts->flatten()->count(),
        ]);

        $parents = ChartOfAccount::orderBy('code')->get();

        return Inertia::render('Accounting/CoA/Index', [
            'accounts' => $accounts,
            'parents' => $parents,
            'types' => $this->getAccountTypes(),
        ]);
    }

    public function create()
    {
        $this->authorize('accounting.create');

        $parents = ChartOfAccount::orderBy('code')->get();

        return Inertia::render('Accounting/CoA/Create', [
            'parents' => $parents,
            'types' => $this->getAccountTypes(),
        ]);
    }

    public function store(Request $request)
    {
        $this->authorize('accounting.create');

        $tenantId = auth()->user()->current_tenant_id;

        $validated = $request->validate([
            'code' => [
                'required', 
                'string', 
                'max:20', 
                Rule::unique('chart_of_accounts')
                    ->where(fn ($query) => $query->where('tenant_id', $tenantId))
            ],
            'name' => 'required|string|max:255',
            'type' => ['required', 'string', Rule::in(ChartOfAccount::TYPES)],
            'subtype' => ['nullable', 'string', Rule::in(ChartOfAccount::SUBTYPES)],
            'parent_id' => 'nullable|tenant_exists:chart_of_accounts,id',
            'description' => 'nullable|string',
            'is_active' => 'boolean',
            ...$this->openingBalanceRules(),
        ]);

        $validated['is_system'] = false;
        $this->prepareOpeningBalance($validated);

        app(OpeningBalanceService::class)->rebuildAfter(function () use ($validated) {
            $account = ChartOfAccount::create($validated);

            return ! OpeningBalanceService::isZero($account->opening_balance);
        });

        return redirect()->route('accounting.coa.index')
            ->with('success', 'Account created successfully.');
    }

    public function edit(ChartOfAccount $chartOfAccount)
    {
        $this->authorize('accounting.edit');

        $parents = ChartOfAccount::where('id', '!=', $chartOfAccount->id)
            ->orderBy('code')
            ->get();

        return Inertia::render('Accounting/CoA/Edit', [
            'account' => $chartOfAccount,
            'parents' => $parents,
            'types' => $this->getAccountTypes(),
            'hasTransactions' => $chartOfAccount->hasJournalLines(),
            'glRoles' => $chartOfAccount->glRoles(),
        ]);
    }

    public function update(Request $request, ChartOfAccount $chartOfAccount)
    {
        $this->authorize('accounting.edit');

        $tenantId = auth()->user()->current_tenant_id;

        $validated = $request->validate([
            'code' => [
                'required', 
                'string', 
                'max:20', 
                Rule::unique('chart_of_accounts')
                    ->ignore($chartOfAccount->id)
                    ->where(fn ($query) => $query->where('tenant_id', $tenantId))
            ],
            'name' => 'required|string|max:255',
            'type' => ['required', 'string', Rule::in(ChartOfAccount::TYPES)],
            'subtype' => ['nullable', 'string', Rule::in(ChartOfAccount::SUBTYPES)],
            'parent_id' => 'nullable|tenant_exists:chart_of_accounts,id',
            'description' => 'nullable|string',
            'is_active' => 'boolean',
            ...$this->openingBalanceRules(),
        ]);

        $this->guardLockedFields($chartOfAccount, $validated);
        $this->prepareOpeningBalance($validated, $chartOfAccount);

        app(OpeningBalanceService::class)->rebuildAfter(function () use ($chartOfAccount, $validated) {
            $account = ChartOfAccount::lockForUpdate()->findOrFail($chartOfAccount->id);
            $account->update($validated);

            return $account->wasChanged(['opening_balance', 'opening_balance_type']);
        });

        return redirect()->route('accounting.coa.index')
            ->with('success', 'Account updated successfully.');
    }

    public function destroy(ChartOfAccount $chartOfAccount)
    {
        $this->authorize('accounting.delete');

        if ($chartOfAccount->is_system) {
            return back()->with('error', 'Ini ialah akaun sistem dan tidak boleh dipadam. (This is a system account and cannot be deleted.)');
        }

        if ($roles = $chartOfAccount->glRoles()) {
            return back()->with('error', $this->glRolesMessage($chartOfAccount, $roles, 'dipadam', 'deleted'));
        }

        if ($chartOfAccount->hasJournalLines()) {
            return back()->with('error', 'Akaun ini sudah mempunyai transaksi dan tidak boleh dipadam. Nyahaktifkan akaun ini sebagai ganti. '
                .'(This account has transactions and cannot be deleted. Deactivate it instead.)');
        }

        $chartOfAccount->delete();

        return redirect()->route('accounting.coa.index')
            ->with('success', 'Account deleted successfully.');
    }

    /**
     * Hide the account from pickers for new entries. Posted lines stay in every report.
     */
    public function deactivate(ChartOfAccount $chartOfAccount)
    {
        $this->authorize('accounting.edit');

        if ($message = $this->deactivationBlocker($chartOfAccount)) {
            return back()->with('error', $message);
        }

        $chartOfAccount->update(['is_active' => false]);

        return back()->with('success', "Akaun {$chartOfAccount->code} telah dinyahaktifkan. (Account {$chartOfAccount->code} deactivated.)");
    }

    public function activate(ChartOfAccount $chartOfAccount)
    {
        $this->authorize('accounting.edit');

        $chartOfAccount->update(['is_active' => true]);

        return back()->with('success', "Akaun {$chartOfAccount->code} telah diaktifkan. (Account {$chartOfAccount->code} activated.)");
    }

    /**
     * Code and type are fixed once the account has journal lines (changing them would
     * move history between statements); the code is also fixed while settings.gl uses it.
     *
     * @throws ValidationException
     */
    private function guardLockedFields(ChartOfAccount $account, array $validated): void
    {
        $errors = [];
        $codeChanged = (string) $validated['code'] !== (string) $account->code;
        $hasLines = $account->hasJournalLines();

        if ($hasLines && $codeChanged) {
            $errors['code'] = 'Kod akaun tidak boleh diubah kerana akaun ini sudah mempunyai transaksi. '
                .'(The account code cannot be changed because the account has transactions.)';
        } elseif ($codeChanged && ($roles = $account->glRoles())) {
            $errors['code'] = $this->glRolesMessage($account, $roles, 'ditukar kodnya', 'given a new code');
        }

        if ($hasLines && $validated['type'] !== $account->type) {
            $errors['type'] = 'Jenis akaun tidak boleh diubah kerana akaun ini sudah mempunyai transaksi. '
                .'(The account type cannot be changed because the account has transactions.)';
        }

        if ($account->is_active && array_key_exists('is_active', $validated) && ! $validated['is_active']
            && ($message = $this->deactivationBlocker($account))) {
            $errors['is_active'] = $message;
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function openingBalanceRules(): array
    {
        return [
            'opening_balance' => 'nullable|numeric|min:0|max:9999999999999.99',
            'opening_balance_type' => 'nullable|in:debit,credit',
        ];
    }

    /**
     * P2-14: normalise the opening balance fields and check they may be set. Requests
     * without the field keep the stored value. The side defaults to the account's natural side.
     *
     * @throws ValidationException
     */
    private function prepareOpeningBalance(array &$validated, ?ChartOfAccount $account = null): void
    {
        if (! array_key_exists('opening_balance', $validated)) {
            unset($validated['opening_balance_type']);

            return;
        }

        $validated['opening_balance'] = $validated['opening_balance'] ?? 0;
        $validated['opening_balance_type'] = $validated['opening_balance_type']
            ?? app(OpeningBalanceService::class)->naturalSide($validated['type']);

        if (OpeningBalanceService::isZero($validated['opening_balance'])) {
            return;
        }

        // Unchanged legacy values do not block saving the rest of the form.
        if ($account
            && OpeningBalanceService::cents($validated['opening_balance']) === OpeningBalanceService::cents($account->opening_balance)
            && $validated['opening_balance_type'] === $account->opening_balance_type) {
            return;
        }

        $error = null;
        if ((string) $validated['code'] === OpeningBalanceService::EQUITY_CODE) {
            $error = 'Akaun 3900 ialah akaun pengimbang baki pembukaan dan tidak boleh mempunyai baki pembukaan sendiri. '
                .'(3900 balances the opening entry and cannot have an opening balance of its own.)';
        } elseif (! in_array($validated['type'], ['asset', 'liability', 'equity'], true)) {
            $error = 'Baki pembukaan hanya untuk akaun aset, liabiliti atau ekuiti. Untung terdahulu dimasukkan ke Pendapatan Tertahan (3200). '
                .'(Opening balances are for asset, liability or equity accounts only. Put prior profit in Retained Earnings, 3200.)';
        } elseif ($account && BankAccount::where('account_id', $account->id)->where('opening_balance', '!=', 0)->exists()) {
            $error = "Akaun {$account->code} dipautkan kepada akaun bank yang mempunyai baki pembukaan. Tetapkan baki pada akaun bank itu. "
                ."(Account {$account->code} is linked to a bank account that has an opening balance. Set the balance on the bank account.)";
        }

        if ($error) {
            throw ValidationException::withMessages(['opening_balance' => $error]);
        }
    }

    private function deactivationBlocker(ChartOfAccount $account): ?string
    {
        if ($account->is_system) {
            return 'Akaun sistem tidak boleh dinyahaktifkan. (System accounts cannot be deactivated.)';
        }

        if ($roles = $account->glRoles()) {
            return $this->glRolesMessage($account, $roles, 'dinyahaktifkan', 'deactivated');
        }

        return null;
    }

    private function glRolesMessage(ChartOfAccount $account, array $roles, string $actionMs, string $actionEn): string
    {
        $list = implode(', ', $roles);

        return "Akaun {$account->code} digunakan dalam Tetapan Syarikat → Akaun GL ({$list}) dan tidak boleh {$actionMs}. "
            ."Tukar tetapan Akaun GL dahulu. (Account {$account->code} is used in Company Settings → GL Accounts ({$list}) "
            ."and cannot be {$actionEn}. Change the GL Accounts settings first.)";
    }

    public function seedDefaults()
    {
        $this->authorize('accounting.create');

        // Check if accounts already exist - prevent duplicate seeding
        $existingCount = ChartOfAccount::count();
        if ($existingCount > 0) {
            return redirect()->route('accounting.coa.index')
                ->with('error', 'Default accounts have already been loaded or Chart of Accounts contains existing data. Cannot seed defaults multiple times.');
        }

        // Use database transaction to ensure atomicity - all or nothing
        try {
            \DB::beginTransaction();

            // Malaysian Standard Chart of Accounts
            $defaultAccounts = [
                // ASSETS (1000-1999)
                ['code' => '1000', 'name' => 'ASSETS', 'type' => 'asset', 'subtype' => null, 'is_system' => true],

                // Current Assets (1100-1199)
                ['code' => '1100', 'name' => 'Current Assets', 'type' => 'asset', 'subtype' => 'current_asset', 'is_system' => true],
                ['code' => '1101', 'name' => 'Cash in Hand', 'type' => 'asset', 'subtype' => 'cash', 'is_system' => false],
                ['code' => '1102', 'name' => 'Cash at Bank - Operating Account', 'type' => 'asset', 'subtype' => 'bank', 'is_system' => false],
                ['code' => '1103', 'name' => 'Cash at Bank - Savings Account', 'type' => 'asset', 'subtype' => 'bank', 'is_system' => false],
                ['code' => '1110', 'name' => 'Accounts Receivable', 'type' => 'asset', 'subtype' => 'receivable', 'is_system' => true],
                ['code' => '1120', 'name' => 'Inventory', 'type' => 'asset', 'subtype' => 'inventory', 'is_system' => false],
                ['code' => '1130', 'name' => 'Prepaid Expenses', 'type' => 'asset', 'subtype' => 'prepaid', 'is_system' => false],

                // Fixed Assets (1200-1299)
                ['code' => '1200', 'name' => 'Fixed Assets', 'type' => 'asset', 'subtype' => 'fixed_asset', 'is_system' => true],
                ['code' => '1201', 'name' => 'Property', 'type' => 'asset', 'subtype' => 'fixed_asset', 'is_system' => false],
                ['code' => '1202', 'name' => 'Equipment', 'type' => 'asset', 'subtype' => 'fixed_asset', 'is_system' => false],
                ['code' => '1203', 'name' => 'Furniture & Fixtures', 'type' => 'asset', 'subtype' => 'fixed_asset', 'is_system' => false],
                ['code' => '1204', 'name' => 'Vehicles', 'type' => 'asset', 'subtype' => 'fixed_asset', 'is_system' => false],
                ['code' => '1205', 'name' => 'Computer & IT Equipment', 'type' => 'asset', 'subtype' => 'fixed_asset', 'is_system' => false],
                ['code' => '1210', 'name' => 'Accumulated Depreciation', 'type' => 'asset', 'subtype' => 'depreciation', 'is_system' => false],

                // LIABILITIES (2000-2999)
                ['code' => '2000', 'name' => 'LIABILITIES', 'type' => 'liability', 'subtype' => null, 'is_system' => true],

                // Current Liabilities (2100-2199)
                ['code' => '2100', 'name' => 'Current Liabilities', 'type' => 'liability', 'subtype' => 'current_liability', 'is_system' => true],
                ['code' => '2101', 'name' => 'Accounts Payable', 'type' => 'liability', 'subtype' => 'payable', 'is_system' => true],
                ['code' => '2102', 'name' => 'Credit Card Payable', 'type' => 'liability', 'subtype' => 'payable', 'is_system' => false],
                ['code' => '2110', 'name' => 'Sales Tax Payable (SST)', 'type' => 'liability', 'subtype' => 'tax_payable', 'is_system' => false],
                ['code' => '2111', 'name' => 'Service Tax Payable', 'type' => 'liability', 'subtype' => 'tax_payable', 'is_system' => false],
                ['code' => '2120', 'name' => 'Accrued Expenses', 'type' => 'liability', 'subtype' => 'accrued', 'is_system' => false],
                ['code' => '2130', 'name' => 'Unearned Revenue', 'type' => 'liability', 'subtype' => 'deferred', 'is_system' => false],

                // Long-term Liabilities (2200-2299)
                ['code' => '2200', 'name' => 'Long-term Liabilities', 'type' => 'liability', 'subtype' => 'long_term', 'is_system' => false],
                ['code' => '2201', 'name' => 'Bank Loan', 'type' => 'liability', 'subtype' => 'loan', 'is_system' => false],
                ['code' => '2202', 'name' => 'Hire Purchase', 'type' => 'liability', 'subtype' => 'loan', 'is_system' => false],

                // EQUITY (3000-3999)
                ['code' => '3000', 'name' => 'EQUITY', 'type' => 'equity', 'subtype' => null, 'is_system' => true],
                ['code' => '3100', 'name' => 'Capital', 'type' => 'equity', 'subtype' => 'capital', 'is_system' => true],
                ['code' => '3200', 'name' => 'Retained Earnings', 'type' => 'equity', 'subtype' => 'retained_earnings', 'is_system' => true],
                ['code' => '3300', 'name' => 'Drawings', 'type' => 'equity', 'subtype' => 'drawings', 'is_system' => false],
                ['code' => '3900', 'name' => 'Opening Balance Equity', 'type' => 'equity', 'subtype' => 'equity', 'is_system' => false],

                // REVENUE / INCOME (4000-4999)
                ['code' => '4000', 'name' => 'REVENUE', 'type' => 'income', 'subtype' => null, 'is_system' => true],
                ['code' => '4100', 'name' => 'Sales Revenue', 'type' => 'income', 'subtype' => 'sales', 'is_system' => true],
                ['code' => '4200', 'name' => 'Service Revenue', 'type' => 'income', 'subtype' => 'service', 'is_system' => false],
                ['code' => '4300', 'name' => 'Other Income', 'type' => 'income', 'subtype' => 'other', 'is_system' => false],
                ['code' => '4301', 'name' => 'Interest Income', 'type' => 'income', 'subtype' => 'interest', 'is_system' => false],
                ['code' => '4302', 'name' => 'Discount Received', 'type' => 'income', 'subtype' => 'discount', 'is_system' => false],

                // COST OF GOODS SOLD (5000-5999)
                ['code' => '5000', 'name' => 'COST OF GOODS SOLD', 'type' => 'cogs', 'subtype' => null, 'is_system' => true],
                ['code' => '5100', 'name' => 'Cost of Goods Sold', 'type' => 'cogs', 'subtype' => 'cogs', 'is_system' => true],
                ['code' => '5200', 'name' => 'Freight & Delivery', 'type' => 'cogs', 'subtype' => 'freight', 'is_system' => false],

                // EXPENSES (6000-6999)
                ['code' => '6000', 'name' => 'EXPENSES', 'type' => 'expense', 'subtype' => null, 'is_system' => true],

                // Operating Expenses
                ['code' => '6100', 'name' => 'Salaries & Wages', 'type' => 'expense', 'subtype' => 'payroll', 'is_system' => false],
                ['code' => '6110', 'name' => 'EPF Contribution', 'type' => 'expense', 'subtype' => 'payroll', 'is_system' => false],
                ['code' => '6111', 'name' => 'SOCSO Contribution', 'type' => 'expense', 'subtype' => 'payroll', 'is_system' => false],
                ['code' => '6112', 'name' => 'EIS Contribution', 'type' => 'expense', 'subtype' => 'payroll', 'is_system' => false],
                ['code' => '6200', 'name' => 'Rent Expense', 'type' => 'expense', 'subtype' => 'operating', 'is_system' => false],
                ['code' => '6210', 'name' => 'Utilities Expense', 'type' => 'expense', 'subtype' => 'operating', 'is_system' => false],
                ['code' => '6220', 'name' => 'Telephone & Internet', 'type' => 'expense', 'subtype' => 'operating', 'is_system' => false],
                ['code' => '6230', 'name' => 'Office Supplies', 'type' => 'expense', 'subtype' => 'operating', 'is_system' => false],
                ['code' => '6240', 'name' => 'Insurance', 'type' => 'expense', 'subtype' => 'operating', 'is_system' => false],
                ['code' => '6250', 'name' => 'Professional Fees', 'type' => 'expense', 'subtype' => 'professional', 'is_system' => false],
                ['code' => '6260', 'name' => 'Marketing & Advertising', 'type' => 'expense', 'subtype' => 'marketing', 'is_system' => false],
                ['code' => '6270', 'name' => 'Repairs & Maintenance', 'type' => 'expense', 'subtype' => 'maintenance', 'is_system' => false],
                ['code' => '6280', 'name' => 'Travel & Transport', 'type' => 'expense', 'subtype' => 'travel', 'is_system' => false],
                ['code' => '6290', 'name' => 'Depreciation Expense', 'type' => 'expense', 'subtype' => 'depreciation', 'is_system' => false],
                ['code' => '6300', 'name' => 'Bank Charges', 'type' => 'expense', 'subtype' => 'bank_charges', 'is_system' => false],
                ['code' => '6310', 'name' => 'Interest Expense', 'type' => 'expense', 'subtype' => 'interest', 'is_system' => false],
                ['code' => '6320', 'name' => 'Bad Debt Expense', 'type' => 'expense', 'subtype' => 'bad_debt', 'is_system' => false],
                ['code' => '6330', 'name' => 'License & Permit Fees', 'type' => 'expense', 'subtype' => 'compliance', 'is_system' => false],
                ['code' => '6900', 'name' => 'Miscellaneous Expense', 'type' => 'expense', 'subtype' => 'other', 'is_system' => false],
            ];

            $createdCount = 0;
            foreach ($defaultAccounts as $account) {
                if ($account['code'] === '3900' && \DB::table('chart_of_accounts')
                    ->where('tenant_id', auth()->user()->current_tenant_id)
                    ->where('code', '3900')
                    ->exists()) {
                    continue;
                }

                ChartOfAccount::create([
                    'code' => $account['code'],
                    'name' => $account['name'],
                    'type' => $account['type'],
                    'subtype' => $account['subtype'],
                    'is_system' => $account['is_system'],
                    'is_active' => true,
                    ...($account['code'] === '3900' ? [
                        'normal_balance' => 'credit',
                        'opening_balance_type' => 'credit',
                        'description' => 'Temporary account for opening balances migrated from the previous accounting system.',
                    ] : []),
                    // tenant_id is automatically set by TenantScoped trait
                ]);
                $createdCount++;
            }

            \DB::commit();

            return redirect()->route('accounting.coa.index')
                ->with('success', 'Default Malaysian Chart of Accounts has been created successfully! ' . $createdCount . ' accounts loaded.');
        } catch (\Exception $e) {
            \DB::rollBack();

            return redirect()->route('accounting.coa.index')
                ->with('error', 'Failed to load default accounts: ' . $e->getMessage());
        }
    }

    private function getAccountTypes()
    {
        return [
            'asset' => 'Asset',
            'liability' => 'Liability',
            'equity' => 'Equity',
            'income' => 'Income',
            'expense' => 'Expense',
            'cogs' => 'Cost of Goods Sold',
        ];
    }
}
