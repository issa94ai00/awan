<?php

use App\Models\Customer;
use App\Models\Employee;
use App\Models\FieldReturnRequest;
use App\Models\FieldVisit;
use App\Models\Product;
use App\Models\ProductWarehouseAssignment;
use App\Models\PurchaseOrder;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Sales\CreditLimitGuard;
use App\Services\TwoFactorService;
use Illuminate\Support\Facades\DB;

/**
 * Covers the gaps the ERP study listed: credit limit, two-factor sign-in, the
 * field-visits backend (ERP-19 to ERP-25) and the device-version gate.
 */
function gapWarehouse(): Warehouse
{
    return Warehouse::create([
        'name' => 'فرع '.uniqid(), 'code' => 'W-'.uniqid(), 'location' => 'x', 'status' => 'active',
        'is_active' => true, 'is_primary' => false, 'location_type' => Warehouse::TYPE_BRANCH,
    ]);
}

function gapRep(Warehouse $w): array
{
    $user = User::factory()->create();
    $employee = Employee::create([
        'name' => 'مندوب', 'email' => $user->email, 'phone' => '+9665'.random_int(10000000, 99999999),
        'position' => 'مندوب مبيعات', 'department' => 'المبيعات', 'hire_date' => now()->subYear()->toDateString(),
        'salary' => 4000, 'status' => 'نشط', 'user_id' => $user->id, 'warehouse_id' => $w->id,
    ]);

    return [$user, $employee];
}

function gapAdmin(): User
{
    return User::factory()->create(['is_admin' => true]);
}

it('computes RFC 6238 TOTP codes', function () {
    $svc = new TwoFactorService;
    // RFC 6238 test secret "12345678901234567890" in base32, T=59 -> 94287082 (8 digits) => last 6 = 287082
    expect($svc->code('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 59))->toBe('287082');
});

it('requires a second factor at login once enrolled', function () {
    $user = User::factory()->create(['password' => 'secret-pass-1']);
    $svc = app(TwoFactorService::class);
    $secret = $svc->generateSecret();
    $user->forceFill([
        'two_factor_secret' => \Illuminate\Support\Facades\Crypt::encryptString($secret),
        'two_factor_confirmed_at' => now(),
    ])->save();

    $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'secret-pass-1'])
        ->assertStatus(401)->assertJsonPath('code', 'two_factor_required');

    $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'secret-pass-1', 'two_factor_code' => '000000'])
        ->assertStatus(401)->assertJsonPath('code', 'two_factor_invalid');

    $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'secret-pass-1', 'two_factor_code' => $svc->code($secret)])
        ->assertOk()->assertJsonPath('success', true);
});

it('burns a recovery code after one use', function () {
    $user = User::factory()->create();
    $svc = app(TwoFactorService::class);
    $codes = $svc->issueRecoveryCodes($user);

    expect($svc->challenge($user->fresh(), $codes[0]))->toBeTrue()
        ->and($svc->challenge($user->fresh(), $codes[0]))->toBeFalse();
});

it('blocks a credit sale past the limit unless an admin overrides', function () {
    $customer = Customer::create(['name' => 'عميل', 'phone' => '+966511111111', 'credit_limit' => 1000, 'balance' => 800]);
    $guard = app(CreditLimitGuard::class);

    expect($guard->check($customer->id, 100))->toBeNull()
        ->and($guard->check($customer->id, 300))->toContain('حد الائتمان');

    $admin = gapAdmin();
    expect($guard->check($customer->id, 300, $admin, true))->toBeNull()
        ->and($guard->check($customer->id, 300, $admin, false))->not->toBeNull();

    $this->assertDatabaseHas('audit_logs', ['action' => 'credit_limit_blocked', 'entity_id' => $customer->id]);
    $this->assertDatabaseHas('audit_logs', ['action' => 'credit_limit_overridden', 'entity_id' => $customer->id]);
});

it('ignores customers with no credit limit', function () {
    $customer = Customer::create(['name' => 'نقدي', 'phone' => '+966522222222', 'credit_limit' => 0, 'balance' => 5000]);

    expect(app(CreditLimitGuard::class)->check($customer->id, 9999))->toBeNull();
});

it('walks a visit from plan to check-in to check-out', function () {
    [$rep, $employee] = gapRep(gapWarehouse());
    $customer = Customer::create(['name' => 'عميلي', 'phone' => '+966533333333', 'employee_id' => $employee->id]);
    $customer->assignEmployee($employee->id);

    $id = $this->actingAs($rep, 'sanctum')->postJson('/api/v1/field/visits', [
        'customer_id' => $customer->id, 'planned_date' => now()->toDateString(),
    ])->assertCreated()->json('data.id');

    $this->actingAs($rep, 'sanctum')->postJson("/api/v1/field/visits/{$id}/check-out", ['outcome' => 'ordered'])->assertStatus(422);
    $this->actingAs($rep, 'sanctum')->postJson("/api/v1/field/visits/{$id}/check-in", ['latitude' => 34.7, 'longitude' => 36.7])->assertOk();
    $this->actingAs($rep, 'sanctum')->postJson("/api/v1/field/visits/{$id}/check-out", ['outcome' => 'ordered'])->assertOk();

    expect(FieldVisit::find($id)->status)->toBe('completed');
});

it('keeps a rep out of another rep\'s visits', function () {
    $w = gapWarehouse();
    [$a, $ea] = gapRep($w);
    [$b] = gapRep($w);
    $customer = Customer::create(['name' => 'ع', 'phone' => '+966544444444', 'employee_id' => $ea->id]);
    $customer->assignEmployee($ea->id);
    $visit = FieldVisit::create(['employee_id' => $ea->id, 'customer_id' => $customer->id, 'planned_date' => now(), 'status' => 'planned']);

    $this->actingAs($b, 'sanctum')->postJson("/api/v1/field/visits/{$visit->id}/check-in", ['latitude' => 1, 'longitude' => 1])->assertNotFound();
});

it('logs a field return as a request, then lets an accountant decide it', function () {
    [$rep, $employee] = gapRep(gapWarehouse());
    $customer = Customer::create(['name' => 'عميل', 'phone' => '+966555555555', 'employee_id' => $employee->id]);
    $customer->assignEmployee($employee->id);
    $product = Product::create(['name_ar' => 'صنف', 'sku' => 'R-1', 'price' => 10, 'cost_price' => 5]);

    $id = $this->actingAs($rep, 'sanctum')->postJson('/api/v1/field/returns', [
        'customer_id' => $customer->id, 'reason' => 'تالف', 'items' => [['product_id' => $product->id, 'quantity' => 2]],
    ])->assertCreated()->json('data.id');

    // A rep may not decide their own request.
    $this->actingAs($rep, 'sanctum')->postJson("/api/v1/field/returns/{$id}/approve")->assertForbidden();

    $this->actingAs(gapAdmin(), 'sanctum')->postJson("/api/v1/field/returns/{$id}/approve")->assertOk();
    expect(FieldReturnRequest::find($id)->status)->toBe('approved');
});

it('stores location only after consent', function () {
    [$rep, $employee] = gapRep(gapWarehouse());
    $point = ['points' => [['latitude' => 34.7, 'longitude' => 36.7]]];

    $this->actingAs($rep, 'sanctum')->postJson('/api/v1/field/location', $point)->assertForbidden();
    $this->actingAs($rep, 'sanctum')->postJson('/api/v1/field/location/consent', ['granted' => true])->assertOk();
    $this->actingAs($rep, 'sanctum')->postJson('/api/v1/field/location', $point)->assertCreated();

    expect(DB::table('field_location_pings')->where('employee_id', $employee->id)->count())->toBe(1);

    DB::table('field_location_pings')->update(['recorded_at' => now()->subDays(40)]);
    $this->artisan('field:prune-locations')->assertSuccessful();
    expect(DB::table('field_location_pings')->count())->toBe(0);
});

it('lets a manager sign a phone out remotely', function () {
    [$rep, $employee] = gapRep(gapWarehouse());
    $rep->createToken('phone');
    expect($rep->tokens()->count())->toBe(1);

    $this->actingAs($rep, 'sanctum')->postJson("/api/v1/field/team/{$employee->id}/revoke-sessions")->assertForbidden();
    $this->actingAs(gapAdmin(), 'sanctum')->postJson("/api/v1/field/team/{$employee->id}/revoke-sessions")->assertOk()->assertJsonPath('data.revoked', 1);
    expect($rep->tokens()->count())->toBe(0);
});

it('refuses app builds below the minimum version and stores device time', function () {
    [$rep] = gapRep(gapWarehouse());
    Setting::set('field_min_app_version', '2.0.0');

    $this->actingAs($rep, 'sanctum')->getJson('/api/v1/field/me', ['X-App-Version' => '1.9.0'])
        ->assertStatus(426)->assertJsonPath('code', 'app_update_required');

    $this->actingAs($rep, 'sanctum')->getJson('/api/v1/field/me', ['X-App-Version' => '2.0.1', 'X-Device-Time' => now()->subMinutes(5)->toIso8601String()])
        ->assertOk()->assertHeader('X-Server-Time');
});

it('drafts a pending purchase order from an MRP recommendation, once', function () {
    $w = gapWarehouse();
    $supplier = Supplier::create(['name' => 'مورد', 'phone' => '+966566666666']);
    $product = Product::create(['name_ar' => 'صنف', 'sku' => 'M-1', 'price' => 10, 'cost_price' => 5]);
    $assignment = ProductWarehouseAssignment::create([
        'product_id' => $product->id, 'warehouse_id' => $w->id, 'supplier_id' => $supplier->id, 'lead_time_days' => 7,
    ]);

    $svc = app(\App\Services\Inventory\MrpService::class);
    $m = new ReflectionMethod($svc, 'createPurchaseOrder');
    $m->setAccessible(true);
    $rec = ['quantity' => 12, 'action' => 'create_order', 'message' => 'مخزون منخفض'];

    $first = $m->invoke($svc, $assignment->load('product'), $rec);
    $second = $m->invoke($svc, $assignment, $rec);

    expect($first['status'])->toBe('pending_approval')->and($second)->toBeNull();
    expect(PurchaseOrder::where('status', 'pending')->count())->toBe(1);
});

it('holds a rep-created customer for manager approval and audits the decision', function () {
    [$rep] = gapRep(gapWarehouse());

    $id = $this->actingAs($rep, 'sanctum')->postJson('/api/v1/field/customers', ['name' => 'جديد', 'phone' => '+966577777777'])
        ->assertCreated()->json('data.id');
    expect(Customer::find($id)->approval_status)->toBe('pending_approval');

    // The rep cannot approve; a manager can.
    $this->actingAs($rep, 'sanctum')->getJson('/api/v1/field/approvals/customers')->assertForbidden();
    $this->actingAs(gapAdmin(), 'sanctum')->postJson("/api/v1/field/approvals/customers/{$id}/reject")->assertStatus(422);
    $this->actingAs(gapAdmin(), 'sanctum')->postJson("/api/v1/field/approvals/customers/{$id}/approve")->assertOk();

    expect(Customer::find($id)->approval_status)->toBe('approved');
    $this->assertDatabaseHas('audit_logs', ['action' => 'customer_approval_approved', 'entity_id' => $id]);
    $this->assertDatabaseHas('notifications', ['user_id' => $rep->id]);
});

it('writes the warehouse hold together with the batch hold when allocating', function () {
    $w = gapWarehouse();
    $product = Product::create(['name_ar' => 'صنف', 'sku' => 'A-1', 'price' => 10, 'cost_price' => 5]);
    \App\Models\WarehouseInventory::create([
        'warehouse_id' => $w->id, 'product_id' => $product->id, 'quantity' => 10, 'available_quantity' => 10,
        'reserved_quantity' => 0, 'damaged_quantity' => 0, 'quarantined_quantity' => 0,
    ]);
    \App\Models\ProductBatch::create([
        'product_id' => $product->id, 'warehouse_id' => $w->id, 'batch_number' => 'B1',
        'quantity' => 10, 'unit_cost' => 5, 'status' => 'available', 'expiry_date' => now()->addYear()->toDateString(),
    ]);

    $allocations = app(\App\Services\InventoryAllocationService::class)->allocate($product->id, 4, $w->id);

    expect($allocations->sum('quantity'))->toBe(4);
    expect((int) \App\Models\WarehouseInventory::where('product_id', $product->id)->value('reserved_quantity'))->toBe(4);
});
