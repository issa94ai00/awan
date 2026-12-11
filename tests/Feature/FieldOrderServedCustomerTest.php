<?php

use App\Models\Customer;
use App\Models\Employee;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseInventory;

/**
 * A sales-scoped rep may only sell to customers they serve
 * (Customer::scopeServedBy). Back-office users are not confined.
 */
function makeRep(Warehouse $branch, string $email): array
{
    $user = User::factory()->create();
    $employee = Employee::create([
        'name' => 'مندوب '.$email,
        'email' => $email,
        'phone' => '+9665'.random_int(10000000, 99999999),
        'position' => 'مندوب مبيعات',
        'department' => 'المبيعات',
        'hire_date' => now()->subYear()->toDateString(),
        'salary' => 4000,
        'status' => 'نشط',
        'user_id' => $user->id,
        'warehouse_id' => $branch->id,
    ]);

    return [$user, $employee];
}

beforeEach(function () {
    $this->branch = Warehouse::create([
        'name' => 'فرع جدة',
        'code' => 'WH-JED',
        'location' => 'جدة',
        'status' => 'active',
        'is_active' => true,
        'is_primary' => true,
        'location_type' => Warehouse::TYPE_BRANCH,
    ]);

    [$this->rep, $this->repEmployee] = makeRep($this->branch, 'rep.a@example.com');
    [, $this->otherEmployee] = makeRep($this->branch, 'rep.b@example.com');

    $product = Product::create(['name_ar' => 'خلاط', 'sku' => 'SKU-1', 'price' => 100, 'cost_price' => 60]);
    $this->product = $product;

    WarehouseInventory::create([
        'warehouse_id' => $this->branch->id,
        'product_id' => $product->id,
        'quantity' => 50,
        'available_quantity' => 50,
        'reserved_quantity' => 0,
        'damaged_quantity' => 0,
        'quarantined_quantity' => 0,
    ]);

    $this->order = fn (User $user, array $payload) => $this->actingAs($user, 'sanctum')
        ->postJson('/api/v1/field/orders', array_merge([
            'warehouse_id' => $this->branch->id,
            'items' => [['product_id' => $this->product->id, 'quantity' => 1]],
        ], $payload));
});

test('a rep can sell to a customer they serve', function () {
    $customer = Customer::create(['name' => 'عميلي', 'phone' => '+966511111111', 'employee_id' => $this->repEmployee->id]);

    ($this->order)($this->rep, ['customer_id' => $customer->id])->assertStatus(201);
});

test('a rep cannot sell to a customer served by someone else', function () {
    $customer = Customer::create(['name' => 'عميل زميل', 'phone' => '+966522222222', 'employee_id' => $this->otherEmployee->id]);

    ($this->order)($this->rep, ['customer_id' => $customer->id])
        ->assertStatus(422)
        ->assertJsonPath('success', false);

    expect(SalesOrder::count())->toBe(0);
});

test('a phone number matching another rep\'s customer is refused, not silently attached', function () {
    $customer = Customer::create(['name' => 'عميل زميل', 'phone' => '+966533333333', 'employee_id' => $this->otherEmployee->id]);

    ($this->order)($this->rep, ['customer_name' => 'اسم آخر', 'customer_phone' => '+966533333333'])
        ->assertStatus(422);

    expect(SalesOrder::count())->toBe(0)
        ->and($customer->fresh()->employee_id)->toBe($this->otherEmployee->id);
});

test('a phone number matching the rep\'s own customer is accepted', function () {
    Customer::create(['name' => 'عميلي', 'phone' => '+966544444444', 'employee_id' => $this->repEmployee->id]);

    ($this->order)($this->rep, ['customer_name' => 'عميلي', 'customer_phone' => '+966544444444'])
        ->assertStatus(201);

    expect(Customer::where('phone', '+966544444444')->count())->toBe(1);
});

test('a new walk-in is created and becomes the rep\'s own customer', function () {
    ($this->order)($this->rep, ['customer_name' => 'زبون جديد', 'customer_phone' => '+966555555555'])
        ->assertStatus(201);

    $customer = Customer::where('phone', '+966555555555')->firstOrFail();

    expect(Customer::servedBy($this->repEmployee->id)->whereKey($customer->id)->exists())->toBeTrue();
});

test('a back-office user without an employee record can sell to any customer', function () {
    $admin = User::factory()->create();
    $customer = Customer::create(['name' => 'عميل زميل', 'phone' => '+966566666666', 'employee_id' => $this->otherEmployee->id]);

    ($this->order)($admin, ['customer_id' => $customer->id])->assertStatus(201);
});

test('a customer awaiting approval may order but is not invoiced on credit (FV-04)', function () {
    $customer = Customer::create(['name' => 'عميل جديد', 'phone' => '+966577777777', 'employee_id' => $this->repEmployee->id, 'approval_status' => 'pending_approval']);

    // Taking the order is allowed ...
    ($this->order)($this->rep, ['customer_id' => $customer->id])->assertStatus(201);

    // ... but confirming it would put the amount on account, which is refused.
    $res = ($this->order)($this->rep, ['customer_id' => $customer->id, 'confirm' => true]);
    expect($res->status())->toBeGreaterThanOrEqual(400);
    expect(\App\Models\Invoice::where('customer_id', $customer->id)->exists())->toBeFalse();

    $customer->update(['approval_status' => 'approved']);
    ($this->order)($this->rep, ['customer_id' => $customer->id, 'confirm' => true])->assertStatus(201);
    expect(\App\Models\Invoice::where('customer_id', $customer->id)->exists())->toBeTrue();
});

test('a rejected customer cannot be sold to', function () {
    $customer = Customer::create(['name' => 'مرفوض', 'phone' => '+966588888888', 'employee_id' => $this->repEmployee->id, 'approval_status' => 'rejected']);

    ($this->order)($this->rep, ['customer_id' => $customer->id])->assertStatus(422);
});
