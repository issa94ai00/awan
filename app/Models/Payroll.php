<?php

namespace App\Models;

use App\Support\DocumentNumbers;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Payroll extends Model
{
    use HasFactory;
    use \App\Models\Concerns\Auditable;

    protected $fillable = [
        'payroll_number',
        'employee_id',
        'pay_period_start',
        'pay_period_end',
        'payment_date',
        'payment_method',
        'basic_salary',
        'overtime_hours',
        'overtime_rate',
        'overtime_pay',
        'bonuses',
        'deductions',
        'deduction_type',
        'net_salary',
        'status',
        'notes',
        'created_by',
    ];

    protected $casts = [
        'basic_salary' => 'decimal:5',
        'overtime_hours' => 'decimal:2',
        'overtime_rate' => 'decimal:5',
        'overtime_pay' => 'decimal:5',
        'bonuses' => 'decimal:5',
        'deductions' => 'decimal:5',
        'net_salary' => 'decimal:5',
        'pay_period_start' => 'date',
        'pay_period_end' => 'date',
        'payment_date' => 'date',
    ];

    const STATUS_PENDING = 'pending';
    const STATUS_PROCESSED = 'processed';
    const STATUS_PAID = 'paid';

    /** Posting key of the entry that recognises the cost. */
    public function accrualKey(): string
    {
        return 'payroll:' . $this->id;
    }

    /** Posting key of the entry that settles it. */
    public function paymentKey(): string
    {
        return 'payroll_paid:' . $this->id;
    }

    /**
     * Whether the cost has already reached the ledger.
     *
     * What makes a payroll record final: once the expense is on the books, its
     * figures describe an entry that has been reported on, so they are no
     * longer free to change.
     */
    public function isAccrued(): bool
    {
        return JournalEntryHeader::where('posting_key', $this->accrualKey())->exists();
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function getStatusTextAttribute()
    {
        return match($this->status) {
            self::STATUS_PENDING => 'معلق',
            self::STATUS_PROCESSED => 'تمت المعالجة',
            self::STATUS_PAID => 'مدفوع',
            default => $this->status,
        };
    }

    public function generatePayrollNumber(): string
    {
        return DocumentNumbers::format('payroll', $this->id ?? Payroll::count() + 1);
    }

    public function calculateNetSalary(): void
    {
        $this->overtime_pay = $this->overtime_hours * $this->overtime_rate;
        $this->net_salary = $this->basic_salary + $this->overtime_pay + $this->bonuses - $this->deductions;
    }
}
