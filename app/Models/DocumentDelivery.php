<?php

namespace App\Models;

use App\Traits\TenantScoped;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/** G0-05: one send of a document to a customer. */
class DocumentDelivery extends Model
{
    use TenantScoped;

    public const CHANNEL_EMAIL = 'email';

    public const CHANNEL_LINK = 'link';

    public const CHANNEL_WHATSAPP = 'whatsapp';

    public const PURPOSE_INVOICE = 'invoice';

    /** G2-02: a payment reminder (sent_by is null when the scheduler sent it). */
    public const PURPOSE_REMINDER = 'reminder';

    public const STATUS_QUEUED = 'queued';

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    /** G2-01: the user opened WhatsApp with the message; whether they pressed send is not known. */
    public const STATUS_OPENED_WA = 'opened_wa';

    protected $guarded = ['id'];

    protected $casts = [
        'sent_at' => 'datetime',
        'meta' => 'array',
    ];

    public function deliverable(): MorphTo
    {
        return $this->morphTo();
    }

    public function share(): BelongsTo
    {
        return $this->belongsTo(DocumentShare::class, 'share_id');
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    /** Status updates from mail events, which may run without a tenant context. */
    public static function mark(int $id, string $status, ?string $error = null): void
    {
        static::withoutGlobalScope('tenant')->whereKey($id)->update(array_filter([
            'status' => $status,
            'sent_at' => $status === self::STATUS_SENT ? now() : null,
            'error' => $error ? mb_substr($error, 0, 1000) : null,
        ], fn ($v) => $v !== null));
    }
}
