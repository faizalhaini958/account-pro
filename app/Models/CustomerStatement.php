<?php

namespace App\Models;

use App\Traits\TenantScoped;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * G3-02: a Statement of Account snapshot, created when a statement is emailed or shared. `data` is
 * the CustomerStatementBuilder::build() output at that moment and never changes.
 */
class CustomerStatement extends Model
{
    use TenantScoped;

    public const FORMAT_ACTIVITY = 'activity';

    public const FORMAT_OPEN_ITEMS = 'open_items';

    /** document_deliveries.purpose for statements. */
    public const DELIVERY_PURPOSE = 'statement';

    protected $guarded = ['id'];

    protected $casts = [
        'period_from' => 'date',
        'period_to' => 'date',
        'closing_balance' => 'decimal:2',
        'data' => 'array',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
