<?php

namespace App\Services;

use App\Models\ChartOfAccount;
use App\Models\ExpenseCategory;

class ExpenseCategoryDefaults
{
    /** Populate an empty tenant category list from its existing expense ledger accounts. */
    public function ensureForCurrentTenant(): void
    {
        if (ExpenseCategory::exists()) {
            return;
        }

        $accounts = ChartOfAccount::query()
            ->where('type', 'expense')
            ->where('is_active', true)
            ->whereDoesntHave('children')
            ->whereNotNull('subtype')
            ->orderBy('code')
            ->get();

        foreach ($accounts as $account) {
            ExpenseCategory::firstOrCreate(
                ['account_id' => $account->id],
                ['name' => $account->name, 'code' => $account->code, 'is_active' => true]
            );
        }
    }
}
