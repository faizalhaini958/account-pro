<?php

namespace App\Models;

use App\Traits\TenantScoped;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * G3-03: an issued Letter of Demand. `invoices`, `details`, `amount` and the PDF at `pdf_path` are
 * fixed at issue (the letter is evidence); only the status changes. See DemandLetterService.
 */
class DemandLetter extends Model
{
    use TenantScoped;

    public const STATUS_ISSUED = 'issued';

    public const STATUS_SETTLED = 'settled';

    public const STATUS_WITHDRAWN = 'withdrawn';

    /** document_deliveries.purpose for demand letters. */
    public const DELIVERY_PURPOSE = 'demand';

    /** Private disk the PDFs are kept on. */
    public const DISK = 'local';

    protected $guarded = ['id'];

    protected $casts = [
        'issued_on' => 'date',
        'deadline_on' => 'date',
        'amount' => 'decimal:2',
        'invoices' => 'array',
        'details' => 'array',
        'settled_at' => 'datetime',
        'withdrawn_at' => 'datetime',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    /** @return list<int> */
    public function invoiceIds(): array
    {
        return array_map('intval', array_column($this->invoices ?? [], 'id'));
    }

    public function filename(): string
    {
        return 'letter-of-demand-'.$this->number.'.pdf';
    }
}
