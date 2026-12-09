<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FieldLocationPing extends Model
{
    public $timestamps = false;

    protected $fillable = ['employee_id', 'latitude', 'longitude', 'accuracy', 'recorded_at', 'device_recorded_at'];

    protected $casts = ['recorded_at' => 'datetime', 'device_recorded_at' => 'datetime', 'latitude' => 'float', 'longitude' => 'float'];
}
