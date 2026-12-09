<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Models\Concerns\GuardsDeletionWithHistory;
use Illuminate\Database\Eloquent\Model;

class Customer extends Model
{
    use HasFactory, GuardsDeletionWithHistory;
    use \App\Models\Concerns\Auditable;

    protected string $auditModule = \App\Models\AuditLog::MODULE_CUSTOMERS;

    /** Identity and credit terms only: balances and purchase totals move on every document, and credentials are never logged. */
    protected array $auditOnly = ['name', 'email', 'phone', 'company', 'status', 'credit_limit', 'tax_number', 'currency', 'employee_id', 'address', 'city'];

    protected static function deletionBlockers(): array
    {
        return [
        'invoices' => ['customer_id', 'فواتير'],
        'sales_orders' => ['customer_id', 'طلبات بيع'],
        'payments' => ['customer_id', 'دفعات'],
        'credit_notes' => ['customer_id', 'إشعارات دائنة'],
        'quotes' => ['customer_id', 'عروض أسعار'],
        'rma_requests' => ['customer_id', 'مرتجعات'],
        ];
    }

    protected $fillable = [
        'name',
        'email',
        'phone',
        'company',
        'address',
        'source',
        'status',
        'notes',
        'balance',
        'credit_limit',
        'approval_status',
        'approval_requested_by',
        'approval_decided_by',
        'approval_decided_at',
        'approval_note',
        'tax_number',
        'city',
        'state',
        'country',
        'postal_code',
        'latitude',
        'longitude',
        'currency',
        'total_purchases',
        'last_purchase_at',
        'password',
        'auth_token',
        'employee_id',
    ];

    protected $casts = [
        'balance' => 'decimal:5',
        'credit_limit' => 'decimal:5',
        'latitude' => 'decimal:7',
        'longitude' => 'decimal:7',
        'total_purchases' => 'decimal:5',
        'last_purchase_at' => 'date',
    ];

    protected $hidden = [
        'password',
        'auth_token',
    ];

    public function tickets()
    {
        return $this->hasMany(Ticket::class);
    }

    public function quotes()
    {
        return $this->hasMany(Quote::class);
    }

    public function salesOrders()
    {
        return $this->hasMany(SalesOrder::class);
    }

    public function invoices()
    {
        return $this->hasMany(Invoice::class);
    }

    public function payments()
    {
        return $this->hasMany(Payment::class);
    }

    public function contacts()
    {
        return $this->morphMany(Contact::class, 'contactable');
    }

    public function rmaRequests()
    {
        return $this->hasMany(RmaRequest::class);
    }

    /** Credits owed to this customer, mostly raised by returns. */
    public function creditNotes()
    {
        return $this->hasMany(CreditNote::class);
    }

    public function updateBalance($amount): void
    {
        $this->increment('balance', $amount);
    }

    public function getRemainingCreditAttribute(): float
    {
        return $this->credit_limit - $this->balance;
    }

    public function employees()
    {
        return $this->belongsToMany(Employee::class, 'customer_employee')
            ->withTimestamps()
            ->withPivot(['id', 'is_primary']);
    }

    public function customerEmployees()
    {
        return $this->belongsToMany(Employee::class, 'customer_employee')
            ->withTimestamps()
            ->withPivot(['id', 'is_primary']);
    }

    public function primaryEmployee()
    {
        return $this->belongsToMany(Employee::class, 'customer_employee')
            ->withTimestamps()
            ->withPivot(['id', 'is_primary'])
            ->wherePivot('is_primary', true);
    }

    /**
     * The customers an employee serves: through the legacy employee_id column
     * or the customer_employee link written when they raise an order.
     */
    public function scopeServedBy($query, int $employeeId)
    {
        return $query->where(function ($q) use ($employeeId) {
            $q->where('customers.employee_id', $employeeId)
                ->orWhereHas('customerEmployees', fn ($linked) => $linked->where('employees.id', $employeeId));
        });
    }

    public function syncPrimaryEmployee(int $employeeId): void
    {
        $this->customerEmployees()->sync(
            $this->customerEmployees()->pluck('employees.id')->mapWithKeys(fn ($id) => [
                (int) $id => ['is_primary' => (int) $id === (int) $employeeId],
            ])->all()
        );

        $this->employee_id = $employeeId;
        $this->saveQuietly();
    }

    /**
     * The rep a new sale for this customer is credited to by default: the
     * primary one, or — with no primary set — the only employee linked.
     */
    public function defaultSalesRepId(): ?int
    {
        if ($this->employee_id) {
            return (int) $this->employee_id;
        }

        $linked = $this->customerEmployees()->pluck('employees.id');

        return $linked->count() === 1 ? (int) $linked->first() : null;
    }

    /**
     * Who serves this customer, set outright (an admin's decision): every
     * employee in $employeeIds is linked, $primaryId — linked too — is the
     * one sales default to, and anyone else is unlinked. The legacy
     * employee_id column follows the primary, so the rep's customer list and
     * every screen reading it agree.
     *
     * @param  array<int,int|string>  $employeeIds
     */
    public function setSalesReps(?int $primaryId, array $employeeIds): void
    {
        $ids = collect($employeeIds)->map(fn ($id) => (int) $id)->filter();
        if ($primaryId) {
            $ids->push($primaryId);
        }

        $this->customerEmployees()->sync(
            $ids->unique()->values()->mapWithKeys(fn ($id) => [
                $id => ['is_primary' => $primaryId !== null && $id === $primaryId],
            ])->all()
        );

        $this->employee_id = $primaryId ?: null;
        $this->saveQuietly();
    }

    /**
     * Records that an employee now serves this customer.
     *
     * Called whenever a rep raises an order for someone: taking the sale is
     * what makes the customer theirs. It is deliberately additive — an
     * existing link is left exactly as it is, so a second rep serving the
     * same customer never demotes the one who already owns the relationship.
     * The first employee to arrive becomes the primary contact.
     */
    public function assignEmployee(int $employeeId): void
    {
        $alreadyLinked = $this->customerEmployees()
            ->where('employees.id', $employeeId)
            ->exists();

        if (! $alreadyLinked) {
            $hasPrimary = $this->customerEmployees()
                ->wherePivot('is_primary', true)
                ->exists();

            $this->customerEmployees()->attach($employeeId, [
                'is_primary' => ! $hasPrimary,
            ]);
        }

        // The legacy single-employee column still drives the rep's customer
        // list, so it is filled in when nobody owns the customer yet.
        if ($this->employee_id === null) {
            $this->employee_id = $employeeId;
            $this->saveQuietly();
        }

        $this->unsetRelation('customerEmployees')
            ->unsetRelation('employees')
            ->unsetRelation('primaryEmployee');
    }

    // Keep the old relationship for backward compatibility
    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }
}
