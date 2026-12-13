<?php

namespace App\Models;

use App\Traits\TenantScoped;
use Illuminate\Database\Eloquent\Model;

/** G2-02: a company's own wording for one message (key × channel × locale). Defaults live in lang/{ms,en}/templates.php. */
class MessageTemplate extends Model
{
    use TenantScoped;

    protected $guarded = ['id'];
}
