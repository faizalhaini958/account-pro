<?php

namespace App\Services;

use App\Models\BankAccount;
use App\Models\Tenant;

class CompanySetup
{
    public function step(?Tenant $tenant): ?string
    {
        if (! $tenant || ! $tenant->setup_required) {
            return null;
        }

        $hasBank = BankAccount::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)
            ->where('is_active', true)
            ->exists();

        return $hasBank ? 'company' : 'bank';
    }
}
