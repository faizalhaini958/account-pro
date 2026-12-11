<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

use App\Traits\TenantScoped;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class ChartOfAccount extends Model
{
    use SoftDeletes, TenantScoped, \Illuminate\Database\Eloquent\Factories\HasFactory;

    /** Values of the `type` enum column. */
    public const TYPES = ['asset', 'liability', 'equity', 'income', 'cogs', 'expense'];

    /** Values of the `subtype` enum column (see 2026_01_18_145028_update_chart_of_accounts_subtype_enum). */
    public const SUBTYPES = [
        'current_asset', 'fixed_asset', 'other_asset',
        'current_liability', 'long_term_liability',
        'equity',
        'revenue', 'other_income',
        'cogs',
        'operating_expense', 'other_expense',
        'cash', 'bank', 'receivable', 'inventory', 'prepaid', 'depreciation',
        'payable', 'tax_payable', 'accrued', 'deferred', 'long_term', 'loan',
        'capital', 'retained_earnings', 'drawings',
        'sales', 'service', 'other', 'interest', 'discount',
        'freight',
        'payroll', 'operating', 'professional', 'marketing', 'maintenance',
        'travel', 'bank_charges', 'bad_debt', 'compliance',
    ];

    protected $guarded = ['id'];

    protected $casts = [
        'opening_balance' => 'decimal:2',
        'is_system' => 'boolean',
        'is_active' => 'boolean',
    ];

    public function parent(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(ChartOfAccount::class, 'parent_id');
    }

    public function journalLines(): HasMany
    {
        return $this->hasMany(JournalLine::class, 'account_id');
    }

    public function hasJournalLines(): bool
    {
        return $this->journalLines()->exists();
    }

    /**
     * GL roles (keys of the tenant's `settings.gl`) that point at this account's code.
     *
     * @return list<string>
     */
    public function glRoles(): array
    {
        $gl = data_get(Tenant::find($this->tenant_id)?->settings, 'gl');

        if (! is_array($gl)) {
            return [];
        }

        return array_keys(array_filter($gl, fn ($code) => (string) $code === (string) $this->code));
    }

    /**
     * Accounts that may be picked for new entries: active ones, plus the ids already
     * selected on the record being edited (so its form still shows the current value).
     */
    public function scopeSelectable(Builder $query, ...$keepIds): Builder
    {
        $keepIds = array_values(array_filter($keepIds));

        return $query->where(function (Builder $q) use ($keepIds) {
            $q->where('is_active', true);

            if ($keepIds !== []) {
                $q->orWhereIn('id', $keepIds);
            }
        });
    }
}
