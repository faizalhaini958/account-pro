<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

use App\Traits\Auditable;
use App\Traits\TenantScoped;
use App\Traits\TracksUser;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Invoice extends Model
{
    use SoftDeletes, TenantScoped, TracksUser, Auditable, \Illuminate\Database\Eloquent\Factories\HasFactory;

    protected $guarded = ['id'];

    protected $appends = ['reference_number'];

    /**
     * Fields to exclude from audit logging
     */
    protected $auditExclude = ['einvoice_data'];

    protected $casts = [
        'date' => 'date',
        'due_date' => 'date',
        'posted_at' => 'datetime',
        'subtotal' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'shipping_amount' => 'decimal:2',
        'total' => 'decimal:2',
        'paid_amount' => 'decimal:2',
        'outstanding_amount' => 'decimal:2',
        'credited_amount' => 'decimal:2',
        'einvoice_data' => 'array',
        'signed_at' => 'datetime',
        'include_qr_code' => 'boolean',
    ];

    protected function referenceNumber(): \Illuminate\Database\Eloquent\Casts\Attribute
    {
        return \Illuminate\Database\Eloquent\Casts\Attribute::make(
            get: fn () => $this->number,
        );
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(InvoiceItem::class)->orderBy('sort_order');
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function allocations()
    {
        return $this->hasMany(ReceiptAllocation::class);
    }

    public function creditNotes(): HasMany
    {
        return $this->hasMany(CreditNote::class);
    }

    /** Statuses of an invoice that has been issued to the customer (excludes draft and void). */
    public const ISSUED_STATUSES = ['posted', 'partial', 'paid'];

    /** P2-04: only issued invoices belong in AR aging, sales and SST reports. */
    public function scopeIssued(\Illuminate\Database\Eloquent\Builder $query): void
    {
        $query->whereIn($this->qualifyColumn('status'), self::ISSUED_STATUSES);
    }

    /**
     * P2-06: the single place an invoice balance is computed.
     *
     * paid      = allocations of receipts that are not void (D4) or deleted
     * credited  = posted credit notes linked to the invoice
     * outstanding = total − paid − credited (never below 0)
     *
     * Drafts and void invoices keep their status; drafts owe nothing yet.
     */
    public function recalculateBalance(): void
    {
        $this->forceFill($this->computeBalance())->save();
    }

    /**
     * The balance fields recalculateBalance() would write, without saving.
     *
     * @return array{paid_amount: float, credited_amount: float, outstanding_amount: float, status: string}
     */
    public function computeBalance(): array
    {
        $paid = round((float) ReceiptAllocation::where('invoice_id', $this->id)
            ->whereHas('receipt', fn ($q) => $q->where('status', '!=', 'void'))
            ->sum('amount'), 2);
        $credited = round((float) $this->creditNotes()->where('status', 'posted')->sum('total'), 2);

        if ($this->status === 'draft' || $this->status === 'void') {
            return ['paid_amount' => $paid, 'credited_amount' => $credited, 'outstanding_amount' => 0.0, 'status' => $this->status];
        }

        $outstanding = max(0, round((float) $this->total - $paid - $credited, 2));

        return [
            'paid_amount' => $paid,
            'credited_amount' => $credited,
            'outstanding_amount' => $outstanding,
            'status' => match (true) {
                $outstanding <= 0 => 'paid',
                $paid + $credited > 0 => 'partial',
                default => 'posted',
            },
        ];
    }

    /**
     * Emails and exports read `invoice_number`; the column is `number`.
     */
    protected function invoiceNumber(): \Illuminate\Database\Eloquent\Casts\Attribute
    {
        return \Illuminate\Database\Eloquent\Casts\Attribute::get(fn () => $this->attributes['number'] ?? null);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
