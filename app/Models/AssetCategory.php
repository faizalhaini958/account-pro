<?php

namespace App\Models;

use App\Traits\Auditable;
use App\Traits\TenantScoped;
use App\Traits\TracksUser;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AssetCategory extends Model
{
    use Auditable, HasFactory, SoftDeletes, TenantScoped, TracksUser;

    protected $guarded = ['id'];

    protected $casts = [
        'useful_life_years' => 'integer',
        'depreciation_rate' => 'decimal:2',
        'salvage_value_percent' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    /**
     * Get the assets in this category.
     */
    public function assets(): HasMany
    {
        return $this->hasMany(Asset::class);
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
     * Scope to get only active categories.
     */
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /**
     * Get the monthly depreciation rate for straight-line method.
     */
    public function getMonthlyDepreciationRateAttribute(): ?float
    {
        if ($this->useful_life_years && $this->useful_life_years > 0) {
            return (100 - ($this->salvage_value_percent ?? 0)) / ($this->useful_life_years * 12);
        }

        return null;
    }
}
