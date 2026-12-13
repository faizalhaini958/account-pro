<?php

namespace App\Models;

use App\Traits\TenantScoped;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class BankAccount extends Model
{
    use \Illuminate\Database\Eloquent\Factories\HasFactory, SoftDeletes, TenantScoped;

    protected $guarded = ['id'];

    protected $casts = [
        'opening_balance' => 'decimal:2',
        'is_active' => 'boolean',
        'show_on_documents' => 'boolean',
    ];

    public function chartOfAccount(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class, 'account_id');
    }

    /**
     * G0-01: accounts a company prints on its invoices. Filters by an explicit tenant id rather than
     * the request's tenant context so queued mail and console rendering print the right company.
     *
     * @return Collection<int, BankAccount>
     */
    public static function forDocuments(int $tenantId): Collection
    {
        return static::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->where('show_on_documents', true)
            ->orderBy('name')
            ->get();
    }
}
