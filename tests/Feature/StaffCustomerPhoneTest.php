<?php

use App\Models\Customer;
use App\Models\Employee;
use App\Models\Feature;
use App\Models\Role;
use App\Models\User;

/**
 * BR-03: the staff client endpoint applies the same phone rule as the field
 * endpoints, so the app cannot save a malformed number the server would accept.
 */
beforeEach(function () {
    $sales = Feature::firstOrCreate(['key' => 'sales'], ['name_ar' => 'المبيعات', 'name_en' => 'Sales', 'group' => 'sales', 'is_enabled' => true]);
    $this->role = Role::firstOrCreate(['name' => 'sells'], ['display_name' => 'مبيعات', 'guard_name' => 'web', 'is_active' => true]);
    $this->role->features()->syncWithoutDetaching([$sales->id]);
    $this->role->givePermissionTo('customers.create');

    $this->rep = User::factory()->create(['is_admin' => false, 'role_id' => $this->role->id]);
    $this->rep->roles()->sync([$this->role->id]);

    Employee::create([
        'user_id' => $this->rep->id, 'first_name' => 'Rep', 'last_name' => 'Phone',
        'email' => 'rep.phone@example.com', 'phone' => '0944000001', 'status' => 'active',
    ]);
});

test('a malformed phone is refused when adding a client', function () {
    $this->actingAs($this->rep, 'sanctum')
        ->postJson('/api/v1/staff/customers', ['name' => 'عميل', 'phone' => 'abc-123'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['phone']);
});

test('a valid Syrian phone is accepted when adding a client', function () {
    $this->actingAs($this->rep, 'sanctum')
        ->postJson('/api/v1/staff/customers', ['name' => 'عميل', 'phone' => '+963 944 123 456'])
        ->assertCreated();
});

test('a malformed phone is refused when editing a client', function () {
    $customer = Customer::create(['name' => 'عميل قائم', 'phone' => '0999000601', 'employee_id' => Employee::where('user_id', $this->rep->id)->value('id')]);

    $this->actingAs($this->rep, 'sanctum')
        ->putJson('/api/v1/staff/customers/'.$customer->id, ['phone' => '12'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['phone']);
});
