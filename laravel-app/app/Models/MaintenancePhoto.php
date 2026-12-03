<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MaintenancePhoto extends Model
{
    protected $fillable = ['path'];

    protected $hidden = ['path'];
}
