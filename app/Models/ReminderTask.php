<?php

namespace App\Models;

use App\Traits\TenantScoped;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * G2-02: a WhatsApp reminder waiting for a person to send it (wa.me links need a click).
 * Created by invoices:payment-reminders; G2-03 lists them and marks them sent or skipped.
 */
class ReminderTask extends Model
{
    use TenantScoped;

    public const STATUS_OPEN = 'open';

    public const STATUS_SENT = 'sent';

    public const STATUS_SKIPPED = 'skipped';

    protected $guarded = ['id'];

    protected $casts = [
        'due_on' => 'date',
        'actioned_at' => 'datetime',
        'offset' => 'integer',
    ];

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function delivery(): BelongsTo
    {
        return $this->belongsTo(DocumentDelivery::class, 'delivery_id');
    }
}
