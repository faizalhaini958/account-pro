<?php

namespace App\Models;

use App\Traits\Auditable;
use App\Traits\TenantScoped;
use App\Traits\TracksUser;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class AssetMaintenance extends Model
{
    use Auditable, HasFactory, SoftDeletes, TenantScoped, TracksUser;

    protected $table = 'asset_maintenances';

    protected $guarded = ['id'];

    protected $casts = [
        'maintenance_date' => 'date',
        'cost' => 'decimal:2',
        'next_maintenance_date' => 'date',
        'maintenance_interval_days' => 'integer',
        'capitalize_cost' => 'boolean',
        'attachments' => 'array',
    ];

    /**
     * Get the asset.
     */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    /**
     * Get the supplier.
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * Get the journal entry.
     */
    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    /**
     * Get the user who performed the maintenance.
     */
    public function performedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'performed_by');
    }

    /**
     * Scope to get completed maintenances.
     */
    public function scopeCompleted($query)
    {
        return $query->where('status', 'completed');
    }

    /**
     * Scope to get scheduled maintenances.
     */
    public function scopeScheduled($query)
    {
        return $query->where('status', 'scheduled');
    }

    /**
     * Scope to get overdue maintenances.
     */
    public function scopeOverdue($query)
    {
        return $query->where('status', 'scheduled')
            ->whereNotNull('next_maintenance_date')
            ->where('next_maintenance_date', '<', now());
    }

    /**
     * Get maintenance type label.
     */
    public function getMaintenanceTypeLabelAttribute(): string
    {
        return match ($this->maintenance_type) {
            'preventive' => 'Preventive',
            'corrective' => 'Corrective',
            'emergency' => 'Emergency',
            'upgrade' => 'Upgrade',
            'inspection' => 'Inspection',
            default => ucfirst($this->maintenance_type),
        };
    }

    /**
     * Get status label.
     */
    public function getStatusLabelAttribute(): string
    {
        return match ($this->status) {
            'scheduled' => 'Scheduled',
            'in_progress' => 'In Progress',
            'completed' => 'Completed',
            'cancelled' => 'Cancelled',
            default => ucfirst($this->status),
        };
    }
}
