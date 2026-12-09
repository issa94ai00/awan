<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DeliveryProof extends Model
{
    protected $fillable = [
        'sales_order_id', 'employee_id', 'recipient_name', 'signature_path', 'photo_path',
        'latitude', 'longitude', 'notes', 'delivered_at', 'device_delivered_at',
    ];

    protected $casts = ['delivered_at' => 'datetime', 'device_delivered_at' => 'datetime'];

    public function salesOrder()
    {
        return $this->belongsTo(SalesOrder::class);
    }
}
