<?php

namespace App\Models;

use App\Models\Concerns\RecordsInBaseCurrency;
use App\Support\DocumentNumbers;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Payment extends Model
{
    use HasFactory;
    use \App\Models\Concerns\Auditable;
    use RecordsInBaseCurrency;

    protected $fillable = [
        'payment_number',
        'invoice_id',
        'customer_id',
        'payment_method',
        'status',
        'amount',
        'payment_date',
        'reference',
        'notes',
        'created_by',
        'currency',
        'exchange_rate',
        'tendered_amount',
        'sales_order_id',
        'purchase_order_id',
    ];

    protected $casts = [
        // Always the base-currency amount — what the invoice, the customer
        // balance and the ledger actually move by.
        'amount' => 'decimal:5',
        'payment_date' => 'date',
        'exchange_rate' => 'decimal:4',
        // What the payer handed over, in `currency`. Null when paid in the
        // base currency, where there is nothing to convert.
        'tendered_amount' => 'decimal:5',
    ];

    const METHOD_CASH = 'cash';
    const METHOD_CARD = 'card';
    const METHOD_BANK_TRANSFER = 'bank_transfer';
    const METHOD_CHECK = 'check';

    const STATUS_PENDING = 'pending';
    const STATUS_COMPLETED = 'completed';
    const STATUS_FAILED = 'failed';
    const STATUS_REFUNDED = 'refunded';

    public function invoice()
    {
        return $this->belongsTo(Invoice::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function salesOrder()
    {
        return $this->belongsTo(SalesOrder::class);
    }

    public function purchaseOrder()
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function getStatusTextAttribute()
    {
        return match($this->status) {
            self::STATUS_PENDING => 'معلق',
            self::STATUS_COMPLETED => 'مكتمل',
            self::STATUS_FAILED => 'فشل',
            self::STATUS_REFUNDED => 'مسترد',
            default => $this->status,
        };
    }

    public function getPaymentMethodTextAttribute()
    {
        return match($this->payment_method) {
            self::METHOD_CASH => 'نقدي',
            self::METHOD_CARD => 'بطاقة',
            self::METHOD_BANK_TRANSFER => 'تحويل بنكي',
            self::METHOD_CHECK => 'شيك',
            default => $this->payment_method,
        };
    }

    public function generatePaymentNumber(): string
    {
        return DocumentNumbers::format('payment', $this->id ?? Payment::count() + 1);
    }
}
