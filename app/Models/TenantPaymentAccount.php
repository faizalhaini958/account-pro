<?php

namespace App\Models;

use App\Traits\TenantScoped;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * G4-01: a company's own CHIP account. `api_key` is encrypted at rest and hidden from arrays/JSON;
 * show `api_key_last4` instead. See ChipConnectionService.
 */
class TenantPaymentAccount extends Model
{
    use TenantScoped;

    public const PROVIDER_CHIP = 'chip';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_DISABLED = 'disabled';

    public const STATUS_ERROR = 'error';

    protected $guarded = ['id'];

    protected $hidden = ['api_key', 'public_key'];

    protected $casts = [
        'api_key' => 'encrypted',
        'is_sandbox' => 'boolean',
        'payment_methods' => 'array',
        'last_checked_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $account) {
            $account->uuid ??= (string) Str::uuid();
        });
    }

    public function clearingBankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class, 'clearing_bank_account_id');
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    /** The company's active CHIP connection, if any. */
    public static function activeChipFor(int $tenantId): ?self
    {
        return static::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->where('provider', self::PROVIDER_CHIP)
            ->where('status', self::STATUS_ACTIVE)
            ->first();
    }
}
