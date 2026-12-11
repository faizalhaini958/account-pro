<?php

namespace App\Models;

use App\Traits\TenantScoped;
use App\Traits\TracksUser;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AssetDepreciation extends Model
{
    use HasFactory, TenantScoped, TracksUser;

    protected $guarded = ['id'];

    protected $casts = [
        'depreciation_date' => 'date',
        'opening_book_value' => 'decimal:2',
        'depreciation_amount' => 'decimal:2',
        'accumulated_depreciation' => 'decimal:2',
        'closing_book_value' => 'decimal:2',
        'posted_at' => 'date',
        'period_year' => 'integer',
        'period_month' => 'integer',
    ];

    /**
     * Get the asset.
     */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    /**
     * Get the journal entry.
     */
    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    /**
     * Scope to get posted depreciations.
     */
    public function scopePosted($query)
    {
        return $query->where('status', 'posted');
    }

    /**
     * Scope to get draft depreciations.
     */
    public function scopeDraft($query)
    {
        return $query->where('status', 'draft');
    }

    /**
     * Scope to filter by period.
     */
    public function scopeForPeriod($query, int $year, int $month)
    {
        return $query->where('period_year', $year)->where('period_month', $month);
    }

    /**
     * Posting date: PostingService dates the journal entry from `$transaction->date`.
     */
    public function getDateAttribute()
    {
        return $this->depreciation_date;
    }

    /**
     * Get the period formatted string.
     */
    public function getPeriodStringAttribute(): string
    {
        return sprintf('%04d-%02d', $this->period_year, $this->period_month);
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
            default => ucfirst(str_replace('_', ' ', $this->depreciation_method)),
        };
    }
}
