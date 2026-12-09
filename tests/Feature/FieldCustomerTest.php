<?php

use App\Models\Customer;
use App\Models\Employee;
use App\Models\ProductVariant;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;

function fieldRep(Warehouse $branch, string $email): array
{
    $user = User::factory()->create();
    $employee = Employee::create([
        'name' => 'مندوب '.$email, 'email' => $email, 'phone' => '+9665'.random_int(10000000, 99999999),
        'position' => 'مندوب مبيعات', 'department' => 'المبيعات', 'hire_date' => now()->subYear()->toDateString(),
        'salary' => 4000, 'status' => 'نشط', 'user_id' => $user->id, 'warehouse_id' => $branch->id,
    ]);

    return [$user, $employee];
}

beforeEach(function () {
    $branch = Warehouse::create([
        'name' => 'فرع', 'code' => 'WH-1', 'location' => 'دمشق', 'status' => 'active',
        'is_active' => true, 'is_primary' => true, 'location_type' => Warehouse::TYPE_BRANCH,
    ]);
    [$this->rep, $this->repEmployee] = fieldRep($branch, 'a@example.com');
    [, $this->otherEmployee] = fieldRep($branch, 'b@example.com');

    $this->post = fn (array $payload, array $headers = []) => $this->actingAs($this->rep, 'sanctum')
        ->postJson('/api/v1/field/customers', $payload, $headers);
});

test('opens a customer, assigns it to the rep and stores coordinates', function () {
    ($this->post)(['name' => 'محل الأمل', 'phone' => '0999123456', 'latitude' => 33.5138, 'longitude' => 36.2765])
        ->assertStatus(201)
        ->assertJsonPath('data.latitude', 33.5138)
        ->assertJsonPath('data.longitude', 36.2765);

    $customer = Customer::where('phone', '0999123456')->firstOrFail();

    expect(Customer::servedBy($this->repEmployee->id)->whereKey($customer->id)->exists())->toBeTrue();
});

test('a malformed phone number is refused', function () {
    ($this->post)(['name' => 'س', 'phone' => '12345'])->assertStatus(422)->assertJsonValidationErrors('phone');

    expect(Customer::count())->toBe(0);
});

test('latitude needs a longitude and both must be in range', function () {
    ($this->post)(['name' => 'س', 'phone' => '0999123456', 'latitude' => 33.5])->assertStatus(422)->assertJsonValidationErrors('longitude');
    ($this->post)(['name' => 'س', 'phone' => '0999123456', 'latitude' => 133.5, 'longitude' => 36])->assertStatus(422)->assertJsonValidationErrors('latitude');
});

test('an existing number returns the same customer instead of a duplicate', function () {
    ($this->post)(['name' => 'محل الأمل', 'phone' => '0999123456'])->assertStatus(201);
    ($this->post)(['name' => 'محل الأمل', 'phone' => '0999123456'])->assertStatus(200);

    expect(Customer::where('phone', '0999123456')->count())->toBe(1);
});

test('a replay with the same Idempotency-Key returns the first response', function () {
    $headers = ['Idempotency-Key' => 'cust-1'];

    $first = ($this->post)(['name' => 'محل الأمل', 'phone' => '0999123456'], $headers)->assertStatus(201);
    $second = ($this->post)(['name' => 'محل الأمل', 'phone' => '0999123456'], $headers);

    $second->assertStatus(201)->assertJsonPath('data.id', $first->json('data.id'));
    expect(Customer::count())->toBe(1);
});

test('a number belonging to another rep is refused', function () {
    Customer::create(['name' => 'عميل زميل', 'phone' => '0999123456', 'employee_id' => $this->otherEmployee->id]);

    ($this->post)(['name' => 'س', 'phone' => '0999123456'])->assertStatus(403);
});

test('the rep can save the location of their own customer but not another rep\'s', function () {
    $mine = Customer::create(['name' => 'عميلي', 'phone' => '0999111111', 'employee_id' => $this->repEmployee->id]);
    $theirs = Customer::create(['name' => 'زميل', 'phone' => '0999222222', 'employee_id' => $this->otherEmployee->id]);

    $this->actingAs($this->rep, 'sanctum')->putJson("/api/v1/field/customers/{$mine->id}/location", ['latitude' => 34.7, 'longitude' => 36.7])
        ->assertOk()->assertJsonPath('data.latitude', 34.7);
    $this->actingAs($this->rep, 'sanctum')->putJson("/api/v1/field/customers/{$theirs->id}/location", ['latitude' => 34.7, 'longitude' => 36.7])
        ->assertStatus(403);
});

test('a variant keeps its quality grade', function () {
    $product = Product::create(['name_ar' => 'خلاط', 'sku' => 'SKU-Q', 'price' => 100, 'cost_price' => 60]);
    $variant = ProductVariant::create(['product_id' => $product->id, 'sku' => 'SKU-Q-A', 'price' => 100, 'stock_quantity' => 1, 'quality_grade' => 'A']);

    expect($variant->fresh()->quality_grade)->toBe('A');
});
