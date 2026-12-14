<?php

namespace App\Models;

use App\Traits\TenantScoped;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** G4-03: one CHIP purchase for one invoice. See PayNowService; paid only by the webhook (G4-04). */
class PaymentRequest extends Model
{
    use TenantScoped;

    public const STATUS_CREATED = 'created';

    public const STATUS_PAID = 'paid';

    public const STATUS_FAILED = 'failed';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_NEEDS_REVIEW = 'needs_review';

    /** G4-06: a held payment the company refunded outside Buku Kira. */
    public const STATUS_REFUNDED = 'refunded';

    /** The amount CHIP says was paid (may differ from what was asked), in cents. */
    public function paidCents(): int
    {
        return (int) ($this->last_payload['payment']['amount'] ?? $this->amount_cents);
    }

    protected $guarded = ['id'];

    protected $casts = [
        'amount_cents' => 'integer',
        'expires_at' => 'datetime',
        'paid_at' => 'datetime',
        'resolved_at' => 'datetime',
        'last_payload' => 'array',
    ];

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function paymentAccount(): BelongsTo
    {
        return $this->belongsTo(TenantPaymentAccount::class, 'payment_account_id');
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    public function receipt(): BelongsTo
    {
        return $this->belongsTo(Receipt::class);
    }
}
