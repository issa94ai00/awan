<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FieldVisit extends Model
{
    public const STATUS_PLANNED = 'planned';
    public const STATUS_IN_PROGRESS = 'in_progress';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_SKIPPED = 'skipped';

    public const OUTCOMES = ['ordered', 'no_order', 'closed', 'collected', 'follow_up', 'other'];

    protected $fillable = [
        'employee_id', 'customer_id', 'route_id', 'planned_date', 'sequence', 'status',
        'check_in_at', 'check_in_lat', 'check_in_lng', 'check_in_accuracy', 'device_check_in_at', 'battery_at_check_in', 'distance_m', 'is_remote_checkin',
        'check_out_at', 'check_out_lat', 'check_out_lng', 'device_check_out_at',
        'outcome', 'outcome_notes', 'created_by',
    ];

    protected $casts = [
        'planned_date' => 'date',
        'check_in_at' => 'datetime',
        'check_out_at' => 'datetime',
        'device_check_in_at' => 'datetime',
        'device_check_out_at' => 'datetime',
        'is_remote_checkin' => 'boolean',
        'check_in_lat' => 'float',
        'check_in_lng' => 'float',
        'check_out_lat' => 'float',
        'check_out_lng' => 'float',
    ];

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function route()
    {
        return $this->belongsTo(FieldRoute::class, 'route_id');
    }

    public function photos()
    {
        return $this->hasMany(FieldVisitPhoto::class);
    }
}
