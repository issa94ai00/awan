<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FieldVisitPhoto extends Model
{
    protected $fillable = ['field_visit_id', 'path', 'caption', 'taken_at'];

    protected $casts = ['taken_at' => 'datetime'];
}
