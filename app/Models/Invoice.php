<?php

namespace App\Models;

use App\Models\Concerns\RecordsInBaseCurrency;
use App\Support\DocumentNumbers;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Invoice extends Model
{
    use HasFactory;
    use \App\Models\Concerns\Auditable;
    use RecordsInBaseCurrency;

    protected $fillable = [
        'invoice_number',
        'customer_id',
        // The rep this sale is credited to. Optional: a counter sale rung up by
        // an admin belongs to nobody, and inventing an attribution would be
        // worse than leaving it empty.
        'assigned_employee_id',
        'sales_order_id',
        'warehouse_id',
        'subtotal',
        'tax',
        'discount',
        // The rates those two were written at, when they were written as rates
        // rather than as figures. Null means the invoice carries amounts only —
        // see the migration that added them.
        'tax_percent',
        'discount_percent',
        'additional_charges',
        'total',
        'paid_amount',
        'due_amount',
        'payment_method',
        'status',
        'notes',
        'created_by',
        'paid_at',
        'currency',
        'exchange_rate',
        'due_date',
        'reference',
    ];

    /**
     * The invoice's goods after its header discount and tax, as a share of
     * its subtotal: what one unit of subtotal was actually charged at.
     */
    public function paidShareOfSubtotal(): float
    {
        $subtotal = (float) $this->subtotal;
        if ($subtotal <= 0) {
            return 1.0;
        }

        return max(0, $subtotal - (float) ($this->discount ?? 0) + (float) ($this->tax ?? 0)) / $subtotal;
    }

    /**
     * Of an amount paid for this invoice's goods, the part that is header
     * tax — so a credit note can hand the tax back to the tax account, not
     * charge it all to sales returns.
     */
    public function taxShareOfPaidGoods(): float
    {
        $paid = (float) $this->subtotal - (float) ($this->discount ?? 0) + (float) ($this->tax ?? 0);

        return $paid > 0 && (float) ($this->tax ?? 0) > 0 ? (float) $this->tax / $paid : 0.0;
    }

    protected $casts = [
        'first_printed_at' => 'datetime',
        'last_printed_at' => 'datetime',
        'subtotal' => 'decimal:5',
        'tax' => 'decimal:5',
        'discount' => 'decimal:5',
        'tax_percent' => 'decimal:2',
        'discount_percent' => 'decimal:2',
        'additional_charges' => 'decimal:5',
        'total' => 'decimal:5',
        'paid_amount' => 'decimal:5',
        'due_amount' => 'decimal:5',
        'paid_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'exchange_rate' => 'decimal:4',
        'due_date' => 'date',
    ];

    const STATUS_PENDING = 'pending';
    const STATUS_CONFIRMED = 'confirmed';
    const STATUS_PROCESSING = 'processing';
    const STATUS_SHIPPED = 'shipped';
    const STATUS_DELIVERED = 'delivered';
    const STATUS_CANCELLED = 'cancelled';

    /**
     * Forward moves only, plus cancelling any time before delivery. Goods that
     * reached the customer come back through a return, not a cancellation.
     * Cancelled is final: coming back from it would need the goods issued and
     * the sale posted again, which no status change does — a new invoice does.
     */
    const TRANSITIONS = [
        self::STATUS_PENDING => [self::STATUS_CONFIRMED, self::STATUS_CANCELLED],
        self::STATUS_CONFIRMED => [self::STATUS_PROCESSING, self::STATUS_CANCELLED],
        self::STATUS_PROCESSING => [self::STATUS_SHIPPED, self::STATUS_CANCELLED],
        self::STATUS_SHIPPED => [self::STATUS_DELIVERED, self::STATUS_CANCELLED],
        self::STATUS_DELIVERED => [],
        self::STATUS_CANCELLED => [],
    ];

    const PAYMENT_CASH = 'cash';
    const PAYMENT_CARD = 'card';
    const PAYMENT_TRANSFER = 'transfer';
    const PAYMENT_CHECK = 'check';

    public function canMoveTo(string $status): bool
    {
        return in_array($status, self::TRANSITIONS[$this->status] ?? [], true);
    }

    /**
     * What is still owed: the total, less credit notes raised against it (a
     * return settles part of the bill without money moving), less what was
     * paid. Negative when the customer paid more than that. A list can load
     * the credit notes' sum as `credited_total` to spare a query per row.
     */
    public function outstanding(): float
    {
        $credited = array_key_exists('credited_total', $this->attributes)
            ? (float) $this->attributes['credited_total']
            : (float) $this->creditNotes()->where('status', '!=', 'cancelled')->sum('total');

        return round((float) $this->total - $credited - (float) $this->paid_amount, 5);
    }

    /**
     * Sets what has been paid, and with it the due column and the paid stamp.
     *
     * The due column stays total less paid — reports sum it as that. The stamp
     * follows outstanding(), net of credit notes: an invoice a return settled
     * the rest of is paid once the money covers what is left, not only once it
     * covers the whole total. An earlier stamp is kept rather than moved to
     * now. `$clearIfOwed` takes it off when money comes back off the invoice;
     * a new collection leaves an unrelated stamp alone.
     */
    public function applyPaid(float $paid, bool $clearIfOwed = true): void
    {
        $this->paid_amount = round($paid, 5);
        $settled = $this->outstanding() <= 0.009;

        $this->update([
            'paid_amount' => $this->paid_amount,
            'due_amount' => max(0, round((float) $this->total - (float) $this->paid_amount, 5)),
            'paid_at' => $settled ? ($this->paid_at ?? now()) : ($clearIfOwed ? null : $this->paid_at),
        ]);
    }

    public static function getStatusOptions(): array
    {
        return [
            self::STATUS_PENDING => 'معلق',
            self::STATUS_CONFIRMED => 'مؤكد',
            self::STATUS_PROCESSING => 'قيد المعالجة',
            self::STATUS_SHIPPED => 'تم الشحن',
            self::STATUS_DELIVERED => 'تم التسليم',
            self::STATUS_CANCELLED => 'ملغي',
        ];
    }

    public static function getPaymentOptions(): array
    {
        return [
            self::PAYMENT_CASH => 'نقدي',
            self::PAYMENT_CARD => 'بطاقة',
            self::PAYMENT_TRANSFER => 'تحويل',
            self::PAYMENT_CHECK => 'شيك',
        ];
    }

    public function getStatusLabelAttribute(): string
    {
        return self::getStatusOptions()[$this->status] ?? $this->status;
    }

    public function getPaymentMethodLabelAttribute(): string
    {
        return self::getPaymentOptions()[$this->payment_method] ?? $this->payment_method;
    }

    /**
     * Whether the invoice has actually been collected.
     *
     * This used to return `status === 'delivered'`, which answers a different
     * question entirely: delivery is about where the goods are, payment about
     * whether the money arrived. A delivered-but-unpaid invoice reported itself
     * as settled, and an invoice paid in full while still in the warehouse
     * reported itself as outstanding. Settlement is decided by the amounts.
     */
    public function isPaid(): bool
    {
        return $this->amountDue() <= 0.009;
    }

    /** What is still owed on this invoice. */
    public function amountDue(): float
    {
        return round((float) $this->total - (float) $this->paid_amount, 2);
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isConfirmed(): bool
    {
        return $this->status === self::STATUS_CONFIRMED;
    }

    public function isProcessing(): bool
    {
        return $this->status === self::STATUS_PROCESSING;
    }

    public function isShipped(): bool
    {
        return $this->status === self::STATUS_SHIPPED;
    }

    public function isDelivered(): bool
    {
        return $this->status === self::STATUS_DELIVERED;
    }

    public function isCancelled(): bool
    {
        return $this->status === self::STATUS_CANCELLED;
    }

    /**
     * Records that the invoice has been settled.
     *
     * It used to set the status to `delivered` — describing the goods as having
     * arrived because the money had, which then fed the wrong figure into every
     * screen reading the status. Only the payment fields are touched; where the
     * goods are is the order's business.
     */
    public function markAsPaid(): void
    {
        $this->update([
            'paid_amount' => $this->total,
            'due_amount' => 0,
            'paid_at' => now(),
        ]);
    }

    public function markAsConfirmed(): void
    {
        $this->update([
            'status' => self::STATUS_CONFIRMED,
        ]);
    }

    public function markAsProcessing(): void
    {
        $this->update([
            'status' => self::STATUS_PROCESSING,
        ]);
    }

    public function markAsShipped(): void
    {
        $this->update([
            'status' => self::STATUS_SHIPPED,
        ]);
    }

    /**
     * Marks the goods delivered. Deliberately does not stamp `paid_at`: it
     * previously did, so delivering an invoice recorded a payment that had
     * never been received.
     */
    public function markAsDelivered(): void
    {
        $this->update(['status' => self::STATUS_DELIVERED]);
    }

    public function cancel(): void
    {
        $this->update([
            'status' => self::STATUS_CANCELLED,
            'paid_at' => null,
        ]);
    }

    // Revenue calculation based on status
    public function isRevenueRecognized(): bool
    {
        return in_array($this->status, [
            self::STATUS_CONFIRMED,
            self::STATUS_PROCESSING,
            self::STATUS_SHIPPED,
            self::STATUS_DELIVERED
        ]);
    }

    public function getRecognizedRevenue(): float
    {
        if ($this->isCancelled()) {
            return 0;
        }
        
        if ($this->isRevenueRecognized()) {
            return (float) $this->total;
        }
        
        return 0;
    }

    public function items(): HasMany
    {
        return $this->hasMany(InvoiceItem::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** The rep credited with the sale, when there is one. */
    public function assignedEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'assigned_employee_id');
    }

    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class);
    }

    /**
     * Invoices a return can be filed against: those whose goods have left.
     * An order's invoice follows the order and sits at `shipped` once it goes
     * out (and stays there through delivery); a direct invoice is finalized
     * at `confirmed`. An order's invoice still at `confirmed` has goods only
     * reserved, which a cancellation undoes, not a return.
     */
    public function scopeReturnable($query)
    {
        return $query->where(function ($q) {
            $q->whereIn('invoices.status', [self::STATUS_SHIPPED, self::STATUS_DELIVERED])
                ->orWhere(fn ($direct) => $direct->where('invoices.status', self::STATUS_CONFIRMED)
                    ->whereNull('invoices.sales_order_id'));
        });
    }

    public function isReturnable(): bool
    {
        return in_array($this->status, [self::STATUS_SHIPPED, self::STATUS_DELIVERED], true)
            || ($this->status === self::STATUS_CONFIRMED && ! $this->sales_order_id);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /** Credits raised against this invoice, typically from returns. */
    public function creditNotes(): HasMany
    {
        return $this->hasMany(CreditNote::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }

    public function generateInvoiceNumber(): string
    {
        $prefix = DocumentNumbers::prefix('invoice');
        $date = now()->format('Ymd');
        $random = strtoupper(substr(uniqid(), -4));
        return "{$prefix}-{$date}-{$random}";
    }
}
