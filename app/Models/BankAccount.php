<?php

namespace App\Models;

use App\Traits\TenantScoped;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class BankAccount extends Model
{
    use \Illuminate\Database\Eloquent\Factories\HasFactory, SoftDeletes, TenantScoped;

    protected $guarded = ['id'];

    protected $casts = [
        'opening_balance' => 'decimal:2',
        'is_active' => 'boolean',
        'show_on_documents' => 'boolean',
    ];

    /** G4-06: public URL of the uploaded payment QR (public page), or null. */
    public function paymentQrUrl(): ?string
    {
        return $this->payment_qr_path ? \Illuminate\Support\Facades\Storage::disk('public')->url($this->payment_qr_path) : null;
    }

    /** G4-06: the QR as a data: URI for PDFs (no dependency on the storage link or DomPDF's chroot). */
    public function paymentQrDataUri(): ?string
    {
        $disk = \Illuminate\Support\Facades\Storage::disk('public');
        if (! $this->payment_qr_path || ! $disk->exists($this->payment_qr_path)) {
            return null;
        }

        return 'data:'.($disk->mimeType($this->payment_qr_path) ?: 'image/png').';base64,'.base64_encode($disk->get($this->payment_qr_path));
    }

    public function chartOfAccount(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class, 'account_id');
    }

    /**
     * G0-01: accounts a company prints on its invoices. Filters by an explicit tenant id rather than
     * the request's tenant context so queued mail and console rendering print the right company.
     *
     * @return Collection<int, BankAccount>
     */
    public static function forDocuments(int $tenantId): Collection
    {
        return static::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->where('show_on_documents', true)
            ->orderBy('name')
            ->get();
    }
}
