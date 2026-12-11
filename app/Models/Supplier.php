<?php

namespace App\Models;

use App\Traits\TenantScoped;
use App\Traits\TracksUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Supplier extends Model
{
    use \Illuminate\Database\Eloquent\Factories\HasFactory, SoftDeletes, TenantScoped, TracksUser;

    protected $guarded = ['id'];

    protected $casts = [
        'is_active' => 'boolean',
        'payment_terms' => 'integer',
    ];
}
