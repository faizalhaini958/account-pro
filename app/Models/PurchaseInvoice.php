<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

use App\Traits\Auditable;
use App\Traits\TenantScoped;
use App\Traits\TracksUser;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class PurchaseInvoice extends Model
{
    use SoftDeletes, TenantScoped, TracksUser, Auditable, \Illuminate\Database\Eloquent\Factories\HasFactory;

    protected $guarded = ['id'];

    protected $casts = [
        'date' => 'date',
        'due_date' => 'date',
        'posted_at' => 'datetime',
        'subtotal' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'total' => 'decimal:2',
        'paid_amount' => 'decimal:2',
        'outstanding_amount' => 'decimal:2',
    ];

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(SupplierPaymentAllocation::class);
    }

    /**
     * P2-10: the single place a bill's balance is computed. Allocations of deleted
     * supplier payments do not count. Drafts and void bills owe nothing.
     */
    public function recalculateBalance(): void
    {
        $paid = round((float) SupplierPaymentAllocation::where('purchase_invoice_id', $this->id)
            ->whereHas('payment')
            ->sum('amount'), 2);

        $this->paid_amount = $paid;

        if ($this->status === 'draft' || $this->status === 'void') {
            $this->outstanding_amount = 0;
        } else {
            $this->outstanding_amount = max(0, round((float) $this->total - $paid, 2));
            $this->status = match (true) {
                $this->outstanding_amount <= 0 => 'paid',
                $paid > 0 => 'partial',
                default => 'posted',
            };
        }

        $this->save();
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseInvoiceItem::class);
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }
}
