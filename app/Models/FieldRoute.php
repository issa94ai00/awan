<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FieldRoute extends Model
{
    protected $fillable = ['name', 'employee_id', 'weekday', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    public function visits()
    {
        return $this->hasMany(FieldVisit::class, 'route_id');
    }
}
