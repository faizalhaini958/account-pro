<?php

namespace App\Models;

use App\Traits\TenantScoped;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockMovement extends Model
{
    use TenantScoped;

    protected $fillable = [
        'tenant_id',
        'product_id',
        'type',
        'quantity',
        'unit_cost',
        'total_cost',
        'balance_quantity',
        'reference',
        'source_type',
        'source_id',
        'cost_breakdown',
        'reversed_at',
        'date',
        'notes',
    ];

    protected $casts = [
        'quantity' => 'decimal:2',
        'unit_cost' => 'decimal:4',
        'total_cost' => 'decimal:2',
        'balance_quantity' => 'decimal:2',
        'date' => 'datetime',
        'cost_breakdown' => 'array',
        'reversed_at' => 'datetime',
    ];

    /** Stock-in types that form FIFO cost layers. */
    public const LAYER_TYPES = ['purchase', 'adjustment_in', 'opening_balance'];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
