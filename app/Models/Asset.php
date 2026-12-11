<?php

namespace App\Models;

use App\Traits\Auditable;
use App\Traits\TenantScoped;
use App\Traits\TracksUser;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Asset extends Model
{
    use Auditable, HasFactory, SoftDeletes, TenantScoped, TracksUser;

    protected $guarded = ['id'];

    protected $casts = [
        'purchase_date' => 'date',
        'in_service_date' => 'date',
        'purchase_cost' => 'decimal:2',
        'salvage_value' => 'decimal:2',
        'depreciation_rate' => 'decimal:2',
        'accumulated_depreciation' => 'decimal:2',
        'current_book_value' => 'decimal:2',
        'last_depreciation_date' => 'date',
        'disposal_date' => 'date',
        'disposal_amount' => 'decimal:2',
        'useful_life_months' => 'integer',
        'attachments' => 'array',
    ];

    protected $appends = ['status_label', 'depreciation_method_label'];

    /**
     * Get the asset category.
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(AssetCategory::class, 'asset_category_id');
    }

    /**
     * Get the asset location.
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(AssetLocation::class, 'asset_location_id');
    }

    /**
     * Get the supplier.
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * Get the user the asset is assigned to.
     */
    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    /**
     * Get the depreciation records.
     */
    public function depreciations(): HasMany
    {
        return $this->hasMany(AssetDepreciation::class)->orderBy('depreciation_date', 'desc');
    }

    /**
     * Get the maintenance records.
     */
    public function maintenances(): HasMany
    {
        return $this->hasMany(AssetMaintenance::class)->orderBy('maintenance_date', 'desc');
    }

    /**
     * Get the disposal journal entry.
     */
    public function disposalJournal(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'disposal_journal_id');
    }

    /**
     * The account that received the disposal proceeds.
     */
    public function disposalAccount(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class, 'disposal_account_id');
    }

    /**
     * Get the asset GL account.
     */
    public function assetAccount(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class, 'asset_account_id');
    }

    /**
     * Get the depreciation expense account.
     */
    public function depreciationAccount(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class, 'depreciation_account_id');
    }

    /**
     * Get the accumulated depreciation account.
     */
    public function accumulatedDepreciationAccount(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class, 'accumulated_depreciation_account_id');
    }

    /**
     * Scope to get only active assets.
     */
    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }

    /**
     * Scope to get assets that can be depreciated.
     */
    public function scopeDepreciable($query)
    {
        return $query->whereIn('status', ['active', 'fully_depreciated'])
            ->where('depreciation_method', '!=', 'none')
            ->where('current_book_value', '>', 0);
    }

    /**
     * Get status label attribute.
     */
    public function getStatusLabelAttribute(): string
    {
        return match ($this->status) {
            'active' => 'Active',
            'inactive' => 'Inactive',
            'disposed' => 'Disposed',
            'sold' => 'Sold',
            'written_off' => 'Written Off',
            'fully_depreciated' => 'Fully Depreciated',
            default => ucfirst($this->status),
        };
    }

    /**
     * Get depreciation method label.
     */
    public function getDepreciationMethodLabelAttribute(): string
    {
        return match ($this->depreciation_method) {
            'straight_line' => 'Straight Line',
            'declining_balance' => 'Declining Balance',
            'sum_of_years' => 'Sum of Years Digits',
            'none' => 'No Depreciation',
            default => ucfirst(str_replace('_', ' ', $this->depreciation_method)),
        };
    }

    /**
     * Calculate monthly depreciation amount based on method.
     */
    public function calculateMonthlyDepreciation(): float
    {
        if ($this->depreciation_method === 'none' || $this->current_book_value <= $this->salvage_value) {
            return 0;
        }

        $depreciableAmount = $this->purchase_cost - $this->salvage_value;

        return match ($this->depreciation_method) {
            'straight_line' => $depreciableAmount / $this->useful_life_months,
            'declining_balance' => $this->current_book_value * (($this->depreciation_rate ?? 20) / 100 / 12),
            'sum_of_years' => $this->calculateSumOfYearsDepreciation(),
            default => 0,
        };
    }

    /**
     * Calculate Sum of Years Digits depreciation.
     */
    protected function calculateSumOfYearsDepreciation(): float
    {
        $totalYears = ceil($this->useful_life_months / 12);
        $sumOfYears = ($totalYears * ($totalYears + 1)) / 2;

        $elapsedMonths = $this->in_service_date
            ? Carbon::parse($this->in_service_date)->diffInMonths(now())
            : Carbon::parse($this->purchase_date)->diffInMonths(now());

        $currentYear = ceil(($elapsedMonths + 1) / 12);
        $remainingYears = max(0, $totalYears - $currentYear + 1);

        $depreciableAmount = $this->purchase_cost - $this->salvage_value;
        $yearlyDepreciation = ($remainingYears / $sumOfYears) * $depreciableAmount;

        return $yearlyDepreciation / 12;
    }

    /**
     * Get remaining useful life in months.
     */
    public function getRemainingUsefulLifeMonthsAttribute(): int
    {
        $startDate = $this->in_service_date ?? $this->purchase_date;
        $elapsedMonths = Carbon::parse($startDate)->diffInMonths(now());

        return max(0, $this->useful_life_months - $elapsedMonths);
    }

    /**
     * Check if the asset is fully depreciated.
     */
    public function isFullyDepreciated(): bool
    {
        return $this->current_book_value <= $this->salvage_value;
    }

    /**
     * Gain (+) or loss (-) on disposal: proceeds less the book value at disposal.
     * (current_book_value is 0 once disposed, so the book value is rebuilt from cost.)
     */
    public function getDisposalGainLossAttribute(): ?float
    {
        if (! $this->disposal_date) {
            return null;
        }

        return round((float) $this->disposal_amount - ((float) $this->purchase_cost - (float) $this->accumulated_depreciation), 2);
    }
}
