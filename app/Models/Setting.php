<?php

namespace App\Models;

use App\Traits\TenantScoped;
use Illuminate\Database\Eloquent\Model;

class Setting extends Model
{
    use TenantScoped;

    protected $guarded = ['id'];
}
