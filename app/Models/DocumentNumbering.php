<?php

namespace App\Models;

use App\Traits\TenantScoped;
use Illuminate\Database\Eloquent\Model;

class DocumentNumbering extends Model
{
    use TenantScoped;

    protected $table = 'document_numbering';

    protected $guarded = ['id'];
}
