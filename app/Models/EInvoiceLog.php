<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EInvoiceLog extends Model
{
    protected $table = 'einvoice_logs';

    protected $guarded = ['id'];

    public function document(): BelongsTo
    {
        return $this->belongsTo(EInvoiceDocument::class, 'einvoice_document_id');
    }
}
