<?php

use App\Models\Customer;
use App\Models\Employee;
use App\Models\FieldVisit;
use App\Models\Invoice;
use App\Models\Setting;
use App\Models\User;
use App\Models\Warehouse;
use Spatie\Permission\Models\Role;

/** Battery on check-in, arrival radius, session-revoked signal, print tracking, cashier role. */
function fbRep(): array
{
    $w = Warehouse::create([
        'name' => 'فرع '.uniqid(), 'code' => 'W-'.uniqid(), 'location' => 'x', 'status' => 'active',
        'is_active' => true, 'is_primary' => false, 'location_type' => Warehouse::TYPE_BRANCH,
    ]);
    $user = User::factory()->create();
    $employee = Employee::create([
        'name' => 'مندوب', 'email' => $user->email, 'phone' => '+9665'.random_int(10000000, 99999999),
        'position' => 'مندوب مبيعات', 'department' => 'المبيعات', 'hire_date' => now()->subYear()->toDateString(),
        'salary' => 4000, 'status' => 'نشط', 'user_id' => $user->id, 'warehouse_id' => $w->id,
    ]);

    return [$user, $employee];
}

function fbVisit(Employee $employee, ?array $coords = null): FieldVisit
{
    $customer = Customer::create(['name' => 'عميل', 'phone' => '+9665'.random_int(10000000, 99999999), 'employee_id' => $employee->id]);
    $customer->assignEmployee($employee->id);
    if ($coords) {
        $customer->forceFill(['latitude' => $coords[0], 'longitude' => $coords[1]])->save();
    }

    return FieldVisit::create(['employee_id' => $employee->id, 'customer_id' => $customer->id, 'planned_date' => now(), 'status' => 'planned']);
}

it('stores the battery level reported at check-in', function () {
    [$user, $employee] = fbRep();
    $visit = fbVisit($employee);

    $this->actingAs($user, 'sanctum')->postJson("/api/v1/field/visits/{$visit->id}/check-in", [
        'latitude' => 34.7, 'longitude' => 36.7, 'battery_level' => 42,
    ])->assertOk()->assertJsonPath('data.battery_at_check_in', 42);
});

it('rejects an out-of-range battery level', function () {
    [$user, $employee] = fbRep();
    $visit = fbVisit($employee);

    $this->actingAs($user, 'sanctum')->postJson("/api/v1/field/visits/{$visit->id}/check-in", [
        'latitude' => 34.7, 'longitude' => 36.7, 'battery_level' => 140,
    ])->assertStatus(422);
});

it('lets a rep check in from anywhere while the arrival radius is off', function () {
    [$user, $employee] = fbRep();
    $visit = fbVisit($employee, [34.7, 36.7]);

    $this->actingAs($user, 'sanctum')->postJson("/api/v1/field/visits/{$visit->id}/check-in", ['latitude' => 35.7, 'longitude' => 36.7])->assertOk();
});

it('refuses a check-in outside the arrival radius and accepts one inside it', function () {
    Setting::set('field_arrival_radius_m', 200);
    [$user, $employee] = fbRep();
    $visit = fbVisit($employee, [34.7000, 36.7000]);

    $this->actingAs($user, 'sanctum')->postJson("/api/v1/field/visits/{$visit->id}/check-in", ['latitude' => 34.7100, 'longitude' => 36.7000])
        ->assertStatus(422)->assertJsonPath('data.reason', 'too_far')->assertJsonPath('data.radius_m', 200);
    expect($visit->refresh()->status)->toBe('planned');

    $this->actingAs($user, 'sanctum')->postJson("/api/v1/field/visits/{$visit->id}/check-in", ['latitude' => 34.7005, 'longitude' => 36.7000])->assertOk();
});

it('accepts a far check-in when strict mode is off and flags it remote (FV-02)', function () {
    Setting::set('field_arrival_radius_m', 200);
    Setting::set('field_arrival_strict', false);
    [$user, $employee] = fbRep();
    $visit = fbVisit($employee, [34.7000, 36.7000]);

    $this->actingAs($user, 'sanctum')->postJson("/api/v1/field/visits/{$visit->id}/check-in", ['latitude' => 34.7100, 'longitude' => 36.7000])->assertOk();
    $visit->refresh();
    expect($visit->is_remote_checkin)->toBeTrue()->and($visit->distance_m)->toBeGreaterThan(200);
});

it('records the distance and no remote flag for an in-range check-in', function () {
    Setting::set('field_arrival_radius_m', 200);
    [$user, $employee] = fbRep();
    $visit = fbVisit($employee, [34.7000, 36.7000]);

    $this->actingAs($user, 'sanctum')->postJson("/api/v1/field/visits/{$visit->id}/check-in", ['latitude' => 34.7005, 'longitude' => 36.7000])->assertOk();
    $visit->refresh();
    expect($visit->is_remote_checkin)->toBeFalse()->and($visit->distance_m)->toBeLessThan(200);
});

it('does not enforce the radius for a customer with no saved location', function () {
    Setting::set('field_arrival_radius_m', 200);
    [$user, $employee] = fbRep();
    $visit = fbVisit($employee);

    $this->actingAs($user, 'sanctum')->postJson("/api/v1/field/visits/{$visit->id}/check-in", ['latitude' => 10, 'longitude' => 10])->assertOk();
});

it('exposes the arrival radius to the app', function () {
    Setting::set('field_arrival_radius_m', 150);
    [$user] = fbRep();

    $this->actingAs($user, 'sanctum')->getJson('/api/v1/field/me')->assertOk()->assertJsonPath('data.settings.arrival_radius_m', 150)->assertJsonPath('data.settings.arrival_strict', true);
});

it('answers session_revoked only for a token an admin revoked', function () {
    [$user, $employee] = fbRep();
    $admin = User::factory()->create(['is_admin' => true]);
    $revoked = $user->createToken('phone')->plainTextToken;
    $stranger = $user->createToken('other')->plainTextToken;

    $this->actingAs($admin, 'sanctum')->postJson("/api/v1/field/team/{$employee->id}/revoke-sessions")->assertOk();
    $this->app['auth']->forgetGuards();

    $this->withHeader('Authorization', 'Bearer '.$revoked)->getJson('/api/v1/field/me')
        ->assertStatus(401)->assertJsonPath('code', 'session_revoked');

    $this->app['auth']->forgetGuards();
    $this->withHeader('Authorization', 'Bearer 99999|doesnotexist')->getJson('/api/v1/field/me')
        ->assertStatus(401)->assertJsonMissingPath('code');
    expect($stranger)->not->toBe($revoked);
});

it('counts prints and flags reprints', function () {
    [$user] = fbRep();
    $customer = Customer::create(['name' => 'عميل', 'phone' => '+966544444441']);
    $invoice = Invoice::create([
        'invoice_number' => 'INV-'.uniqid(), 'customer_id' => $customer->id, 'status' => 'sent',
        'subtotal' => 10, 'tax' => 0, 'total' => 10, 'due_amount' => 10,
    ]);
    $admin = User::factory()->create(['is_admin' => true]);

    $this->actingAs($admin, 'sanctum')->postJson("/api/v1/field/invoices/{$invoice->id}/printed")
        ->assertOk()->assertJsonPath('data.print_count', 1)->assertJsonPath('data.is_reprint', false);
    $this->actingAs($admin, 'sanctum')->postJson("/api/v1/field/invoices/{$invoice->id}/printed")
        ->assertOk()->assertJsonPath('data.print_count', 2)->assertJsonPath('data.is_reprint', true);

    expect($invoice->refresh()->first_printed_at)->not->toBeNull();
});

it('ships a cashier role that can sell and collect but not approve', function () {
    $role = Role::where('name', 'cashier')->first();

    expect($role)->not->toBeNull()
        ->and($role->hasPermissionTo('field.collect'))->toBeTrue()
        ->and($role->hasPermissionTo('sales.create'))->toBeTrue()
        ->and($role->hasPermissionTo('field.approvals.manage'))->toBeFalse();
});

it('lists visits across reps for the office with distance and battery', function () {
    [, $employee] = fbRep();
    $visit = fbVisit($employee, [34.7000, 36.7000]);
    $visit->update([
        'status' => 'completed', 'check_in_at' => now()->subMinutes(30), 'check_out_at' => now(),
        'check_in_lat' => 34.7010, 'check_in_lng' => 36.7000, 'battery_at_check_in' => 15, 'outcome' => 'ordered',
    ]);
    $admin = User::factory()->create(['is_admin' => true]);

    $row = $this->actingAs($admin, 'sanctum')->getJson('/api/v1/admin/field/visits')->assertOk()->json('data.data.0');
    expect($row['battery_at_check_in'])->toBe(15)
        ->and($row['duration_minutes'])->toBe(30)
        ->and($row['distance_at_check_in_m'])->toBeBetween(100, 125)
        ->and($row['employee']['id'])->toBe($employee->id);

    $this->actingAs($admin, 'sanctum')->getJson('/api/v1/admin/field/visits?low_battery=1')->assertOk()->assertJsonCount(1, 'data.data');
    $this->actingAs($admin, 'sanctum')->getJson('/api/v1/admin/field/visits?status=skipped')->assertOk()->assertJsonCount(0, 'data.data');
});

it('keeps the office visit list away from reps without the team permission', function () {
    [$rep] = fbRep();

    $this->actingAs($rep, 'sanctum')->getJson('/api/v1/admin/field/visits')->assertStatus(403);
});

it('saves the arrival radius from the settings screen', function () {
    $admin = User::factory()->create(['is_admin' => true]);

    $this->actingAs($admin, 'sanctum')->postJson('/api/v1/settings', ['settings' => ['field_arrival_radius_m' => 250, 'field_require_variant' => '1']])->assertOk();

    expect((int) Setting::get('field_arrival_radius_m'))->toBe(250);
});
