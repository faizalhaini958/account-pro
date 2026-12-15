<?php

namespace App\Models;

use App\Traits\Auditable;
use App\Traits\TenantScoped;
use App\Traits\TracksUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class CashTransaction extends Model
{
    use Auditable, SoftDeletes, TenantScoped, TracksUser;

    protected $guarded = ['id'];

    protected $casts = [
        'date' => 'date',
        'amount' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'total' => 'decimal:2',
        'amount_paid' => 'decimal:2',
    ];

    protected $appends = ['receipt_url', 'balance_due', 'payment_status'];

    /**
     * Check if this is a cash receipt sold on credit (hutang): the customer pays later.
     */
    public function isCredit(): bool
    {
        return $this->payment_method === 'credit';
    }

    /**
     * What the customer still owes on a credit sale; 0 for anything paid on the spot.
     */
    public function getBalanceDueAttribute(): float
    {
        if (! $this->isCredit() || $this->status === 'void') {
            return 0.0;
        }

        return max(0.0, round((float) $this->total - (float) $this->amount_paid, 2));
    }

    /**
     * unpaid | partial | paid for a credit sale; null otherwise.
     */
    public function getPaymentStatusAttribute(): ?string
    {
        if (! $this->isCredit()) {
            return null;
        }
        if ($this->balance_due <= 0 && $this->status !== 'void') {
            return 'paid';
        }

        return (float) $this->amount_paid > 0 ? 'partial' : 'unpaid';
    }

    /**
     * Get the receipt URL attribute
     */
    public function getReceiptUrlAttribute(): ?string
    {
        return $this->receipt_path
            ? route('sales.cash-transactions.receipt', $this, false)
            : null;
    }

    /**
     * Check if this is a cash sale
     */
    public function isCashSale(): bool
    {
        return $this->type === 'cash_sale';
    }

    /**
     * Check if this is a cash expense
     */
    public function isCashExpense(): bool
    {
        return $this->type === 'cash_expense';
    }

    /**
     * Customer relationship (for cash sales)
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * Product relationship (for cash sales)
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * Supplier relationship (for cash expenses)
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * Expense category relationship (for cash expenses)
     */
    public function expenseCategory(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class);
    }

    /**
     * Bank account relationship
     */
    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    /**
     * Payments collected against a credit sale
     */
    public function payments(): HasMany
    {
        return $this->hasMany(CashTransactionPayment::class)->orderBy('date')->orderBy('id');
    }

    /**
     * Journal entry relationship
     */
    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    /**
     * Tenant relationship
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * Scope to filter by type
     */
    public function scopeOfType($query, string $type)
    {
        return $query->where('type', $type);
    }

    /**
     * Scope for cash sales only
     */
    public function scopeCashSales($query)
    {
        return $query->where('type', 'cash_sale');
    }

    /**
     * Scope for confirmed credit sales that are not fully paid
     */
    public function scopeOutstandingCredit($query)
    {
        return $query->where('type', 'cash_sale')
            ->where('payment_method', 'credit')
            ->where('status', 'posted')
            ->whereColumn('amount_paid', '<', 'total');
    }

    /**
     * Scope for cash expenses only
     */
    public function scopeCashExpenses($query)
    {
        return $query->where('type', 'cash_expense');
    }
}
