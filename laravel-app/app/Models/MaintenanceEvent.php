<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MaintenanceEvent extends Model
{
    protected $fillable = ['actor_id', 'description'];
}
