<?php

use App\Models\Customer;
use App\Models\Employee;
use App\Models\Invoice;
use App\Models\User;
use App\Models\Warehouse;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * ERP-25 scope (plan step 1): a sales rep who holds `field.collect` sees and
 * opens the account of only the customers they serve. Collectors see the whole
 * customer book.
 */
function scopeUser(string $role, bool $withEmployee = true): array
{
    Permission::findOrCreate('field.collect', 'web');
    $roleModel = Role::findOrCreate($role, 'web');
    $roleModel->givePermissionTo('field.collect');

    $user = User::factory()->create();
    $user->assignRole($roleModel);
    $employee = null;

    if ($withEmployee) {
        $w = Warehouse::create([
            'name' => 'فرع '.uniqid(), 'code' => 'W-'.uniqid(), 'location' => 'x', 'status' => 'active',
            'is_active' => true, 'is_primary' => false, 'location_type' => Warehouse::TYPE_BRANCH,
        ]);
        $employee = Employee::create([
            'name' => 'موظف', 'email' => $user->email, 'phone' => '+9665'.random_int(10000000, 99999999),
            'position' => 'مندوب', 'department' => 'المبيعات', 'hire_date' => now()->subYear()->toDateString(),
            'salary' => 3000, 'status' => 'نشط', 'user_id' => $user->id, 'warehouse_id' => $w->id,
        ]);
    }

    return [$user, $employee];
}

function scopeInvoice(string $name, ?int $employeeId): Invoice
{
    $customer = Customer::create(['name' => $name, 'phone' => '+96654'.random_int(1000000, 9999999), 'employee_id' => $employeeId]);

    return Invoice::create([
        'invoice_number' => 'INV-'.uniqid(), 'customer_id' => $customer->id, 'status' => 'sent',
        'subtotal' => 100, 'tax' => 0, 'total' => 100, 'due_amount' => 100,
    ]);
}

it('lists only the outstanding invoices of the customers a rep serves', function () {
    [$rep, $employee] = scopeUser('sells');
    $mine = scopeInvoice('عميلي', $employee->id);
    $theirs = scopeInvoice('عميل آخر', null);

    $ids = collect($this->actingAs($rep, 'sanctum')->getJson('/api/v1/field/collections/outstanding')
        ->assertOk()->json('data'))->pluck('invoice_id');

    expect($ids)->toContain($mine->id)->not->toContain($theirs->id);
});

it('refuses a rep the account of a customer they do not serve', function () {
    [$rep, $employee] = scopeUser('sells');
    $theirs = scopeInvoice('عميل آخر', null);

    $this->actingAs($rep, 'sanctum')
        ->getJson("/api/v1/field/collections/customers/{$theirs->customer_id}/account")
        ->assertForbidden();
});

it('shows a rep the account of a customer they serve', function () {
    [$rep, $employee] = scopeUser('sells');
    $mine = scopeInvoice('عميلي', $employee->id);

    $this->actingAs($rep, 'sanctum')
        ->getJson("/api/v1/field/collections/customers/{$mine->customer_id}/account")
        ->assertOk();
});

it('lets a collector see the whole customer book', function () {
    [$collector] = scopeUser('collector');
    $theirs = scopeInvoice('أي عميل', null);

    $ids = collect($this->actingAs($collector, 'sanctum')->getJson('/api/v1/field/collections/outstanding')
        ->assertOk()->json('data'))->pluck('invoice_id');

    expect($ids)->toContain($theirs->id);

    $this->actingAs($collector, 'sanctum')
        ->getJson("/api/v1/field/collections/customers/{$theirs->customer_id}/account")
        ->assertOk();
});
