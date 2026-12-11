<?php

namespace App\Models;

use App\Traits\TenantScoped;
use App\Traits\TracksUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One bank statement reconciled against the books. While `draft` the ticks can change;
 * once `completed` its lines count as cleared in every later reconciliation.
 */
class BankReconciliation extends Model
{
    use TenantScoped, TracksUser;

    protected $guarded = ['id'];

    protected $casts = [
        'statement_date' => 'date',
        'statement_balance' => 'decimal:2',
        'cleared_balance' => 'decimal:2',
        'book_balance' => 'decimal:2',
        'completed_at' => 'datetime',
    ];

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class)->withTrashed();
    }

    public function lines(): HasMany
    {
        return $this->hasMany(JournalLine::class);
    }

    public function completer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }
}
