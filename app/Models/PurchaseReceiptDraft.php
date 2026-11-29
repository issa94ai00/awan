<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PurchaseReceiptDraft extends Model
{
    protected $fillable = ['user_id', 'supplier_id', 'items_count', 'payload'];

    protected $casts = ['payload' => 'array'];

    public function supplier()
    {
        return $this->belongsTo(Supplier::class);
    }
}
