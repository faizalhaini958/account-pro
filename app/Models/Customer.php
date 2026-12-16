<?php

namespace App\Models;

use App\Traits\TenantScoped;
use App\Traits\TracksUser;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Customer extends Model
{
    use HasFactory, SoftDeletes, TenantScoped, TracksUser;

    protected $guarded = ['id'];

    protected $appends = ['address', 'postal_code', 'tax_identification_number'];

    protected function address(): \Illuminate\Database\Eloquent\Casts\Attribute
    {
        return \Illuminate\Database\Eloquent\Casts\Attribute::make(
            get: fn () => $this->billing_address,
            set: fn ($value) => ['billing_address' => $value, 'address_line_1' => $value ? explode("\n", $value)[0] : null],
        );
    }

    protected function postalCode(): \Illuminate\Database\Eloquent\Casts\Attribute
    {
        return \Illuminate\Database\Eloquent\Casts\Attribute::make(
            get: fn () => $this->postcode,
            set: fn ($value) => ['postcode' => $value],
        );
    }

    protected function taxIdentificationNumber(): \Illuminate\Database\Eloquent\Casts\Attribute
    {
        return \Illuminate\Database\Eloquent\Casts\Attribute::make(
            get: fn () => $this->tin,
            set: fn ($value) => ['tin' => $value],
        );
    }

    protected $casts = [
        'einvoice_data' => 'array',
        'is_active' => 'boolean',
        'in_dispute' => 'boolean',
        'credit_limit' => 'integer',
        'credit_days' => 'integer',
    ];

    protected function tin(): \Illuminate\Database\Eloquent\Casts\Attribute
    {
        return \Illuminate\Database\Eloquent\Casts\Attribute::make(
            get: fn ($value) => $value ?: ($this->einvoice_data['tin'] ?? null),
        );
    }

    protected function idNumber(): \Illuminate\Database\Eloquent\Casts\Attribute
    {
        return \Illuminate\Database\Eloquent\Casts\Attribute::make(
            get: fn () => $this->einvoice_data['id_number'] ?? null,
        );
    }

    protected function idType(): \Illuminate\Database\Eloquent\Casts\Attribute
    {
        return \Illuminate\Database\Eloquent\Casts\Attribute::make(
            get: fn () => $this->einvoice_data['id_type'] ?? null,
        );
    }

    protected function contactNumber(): \Illuminate\Database\Eloquent\Casts\Attribute
    {
        return \Illuminate\Database\Eloquent\Casts\Attribute::make(
            get: fn () => $this->phone,
        );
    }

    protected function addressLine1(): \Illuminate\Database\Eloquent\Casts\Attribute
    {
        return \Illuminate\Database\Eloquent\Casts\Attribute::make(
            get: function () {
                $lines = explode("\n", $this->address ?? '');

                return $lines[0] ?? '';
            },
        );
    }

    protected function addressLine2(): \Illuminate\Database\Eloquent\Casts\Attribute
    {
        return \Illuminate\Database\Eloquent\Casts\Attribute::make(
            get: function () {
                $lines = explode("\n", $this->address ?? '');

                return $lines[1] ?? '';
            },
        );
    }

    protected function addressLine3(): \Illuminate\Database\Eloquent\Casts\Attribute
    {
        return \Illuminate\Database\Eloquent\Casts\Attribute::make(
            get: function () {
                $lines = explode("\n", $this->address ?? '');

                return $lines[2] ?? '';
            },
        );
    }

    /** G3-01 */
    public function invoices(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    /** G3-01 */
    public function receipts(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Receipt::class);
    }

    /** G3-01 */
    public function creditNotes(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(CreditNote::class);
    }
}
