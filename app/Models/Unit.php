<?php

namespace App\Models;

use App\Traits\TenantScoped;
use Illuminate\Database\Eloquent\Model;

class Unit extends Model
{
    use TenantScoped;

    protected $guarded = ['id'];
}
