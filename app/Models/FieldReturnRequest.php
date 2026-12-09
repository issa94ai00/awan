<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A return logged in the field, waiting for the accountant to raise the credit note. */
class FieldReturnRequest extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';

    protected $fillable = [
        'request_number', 'employee_id', 'customer_id', 'invoice_id', 'status', 'reason', 'items',
        'decided_by', 'decided_at', 'decision_note', 'credit_note_id', 'device_created_at',
    ];

    protected $casts = ['items' => 'array', 'decided_at' => 'datetime', 'device_created_at' => 'datetime'];

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function invoice()
    {
        return $this->belongsTo(Invoice::class);
    }

    public function creditNote()
    {
        return $this->belongsTo(CreditNote::class);
    }
}
