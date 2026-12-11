<?php

namespace App\Models;

use App\Observers\TransactionObserver;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;

/**
 * The one subscription-payment record (P3-09). Status: pending | success | failed | refunded.
 */
#[ObservedBy([TransactionObserver::class])]
class Transaction extends Model
{
    protected $fillable = [
        'user_id',
        'plan_id',
        'subscription_id',
        'gateway',
        'transaction_id',
        'amount',
        'currency',
        'status',
        'metadata',
        'gateway_response',
        'paid_at',
    ];

    protected $casts = [
        'metadata' => 'array',
        'gateway_response' => 'array',
        'amount' => 'decimal:2',
        'paid_at' => 'datetime',
    ];

    public function subscription()
    {
        return $this->belongsTo(UserSubscription::class, 'subscription_id');
    }

    public function scopeSuccessful($query)
    {
        return $query->where('status', 'success');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function plan()
    {
        return $this->belongsTo(SubscriptionPlan::class);
    }
}
