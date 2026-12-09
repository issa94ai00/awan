<?php

use App\Models\Customer;
use App\Models\Employee;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\Setting;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseInventory;
use App\Services\KpiService;

/**
 * Rehearsal of the Awaan POS offline queue against the real HTTP stack.
 *
 * The phone queues writes, replays them when the network returns, may replay
 * the same write twice (a response lost in flight), may send an order before the
 * customer it needs has synced, and may log in again between attempts. The
 * study's target is zero duplicate orders after a re-sync. Every case here uses
 * real Sanctum tokens, because the idempotency scope is derived from them.
 */
beforeEach(function () {
    $this->main = Warehouse::create([
        'name' => 'المستودع الرئيسي', 'code' => 'WH-M', 'location' => 'x', 'status' => 'active',
        'is_active' => true, 'is_primary' => true, 'location_type' => Warehouse::TYPE_WAREHOUSE,
    ]);
    $this->branch = Warehouse::create([
        'name' => 'فرع', 'code' => 'WH-B', 'location' => 'x', 'status' => 'active',
        'is_active' => true, 'is_primary' => false, 'location_type' => Warehouse::TYPE_BRANCH,
    ]);

    $this->product = Product::create(['name_ar' => 'صنف', 'sku' => 'OFF-1', 'price' => 100, 'cost_price' => 60]);

    $this->stock = fn (Warehouse $w, int $qty) => WarehouseInventory::create([
        'warehouse_id' => $w->id, 'product_id' => $this->product->id, 'quantity' => $qty,
        'available_quantity' => $qty, 'reserved_quantity' => 0, 'damaged_quantity' => 0, 'quarantined_quantity' => 0,
    ]);

    $this->rep = function (string $tag = 'a'): User {
        $user = User::factory()->create();
        Employee::create([
            'name' => "مندوب {$tag}", 'email' => "rep.{$tag}@example.com", 'phone' => '+9665'.random_int(10000000, 99999999),
            'position' => 'مندوب مبيعات', 'department' => 'المبيعات', 'hire_date' => now()->subYear()->toDateString(),
            'salary' => 4000, 'status' => 'نشط', 'user_id' => $user->id, 'warehouse_id' => $this->branch->id,
        ]);

        return $user;
    };

    $this->token = fn (User $u): string => $u->createToken('phone')->plainTextToken;

    // One queued operation as the phone would send it.
    // One queued operation as the phone would send it. Each call is its own HTTP
    // request, so the guard user the previous call resolved is dropped first.
    $this->send = function (string $token, string $method, string $uri, array $body = [], ?string $key = null, array $headers = []) {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token)
            ->withHeaders(array_filter(array_merge(['Idempotency-Key' => $key, 'X-App-Version' => '9.9.9'], $headers)))
            ->json($method, "/api/v1/field/{$uri}", $body);
    };

    $this->orderBody = fn (array $extra = [], int $qty = 2) => array_merge([
        'customer_name' => 'عميل', 'customer_phone' => '+966500000077',
        'items' => [['product_id' => $this->product->id, 'quantity' => $qty]],
    ], $extra);
});

test('replaying a lost-response order creates one order and holds stock once', function () {
    ($this->stock)($this->branch, 10);
    $token = ($this->token)(($this->rep)());
    $body = ($this->orderBody)(['confirm' => true]);

    $first = ($this->send)($token, 'POST', 'orders', $body, 'ord-1')->assertCreated();
    $again = ($this->send)($token, 'POST', 'orders', $body, 'ord-1')->assertCreated();

    expect($again->headers->get('Idempotent-Replayed'))->toBe('true')
        ->and($again->json('data.order.id'))->toBe($first->json('data.order.id'))
        ->and(SalesOrder::count())->toBe(1)
        ->and((int) WarehouseInventory::where('warehouse_id', $this->branch->id)->value('reserved_quantity'))->toBe(2);
});

test('a replayed customer create is one customer, then the order can use it', function () {
    ($this->stock)($this->branch, 10);
    $token = ($this->token)(($this->rep)());
    $customer = ['name' => 'عميل جديد', 'phone' => '+966511111111'];

    $a = ($this->send)($token, 'POST', 'customers', $customer, 'cust-1');
    $b = ($this->send)($token, 'POST', 'customers', $customer, 'cust-1');

    expect($b->getStatusCode())->toBe($a->getStatusCode())
        ->and(Customer::where('phone', '+966511111111')->count())->toBe(1);
});

test('an order that arrives before its customer succeeds on retry with the same key', function () {
    ($this->stock)($this->branch, 10);
    $rep = ($this->rep)();
    $token = ($this->token)($rep);

    // The customer id the phone holds has not reached the server yet.
    ($this->send)($token, 'POST', 'orders', ['customer_id' => 999999] + ($this->orderBody)(), 'ord-dep')->assertStatus(422);

    $customer = Customer::create(['name' => 'وصل لاحقاً', 'phone' => '+966522222222', 'employee_id' => $rep->employee->id]);
    $customer->assignEmployee($rep->employee->id);

    // The queue retries the same operation, same key, once its dependency is in.
    ($this->send)($token, 'POST', 'orders', ['customer_id' => $customer->id] + ($this->orderBody)(), 'ord-dep')->assertCreated();

    expect(SalesOrder::count())->toBe(1);
});

test('the supply prompt can be answered under the same key', function () {
    ($this->stock)($this->branch, 1);
    ($this->stock)($this->main, 10);
    $token = ($this->token)(($this->rep)());

    $prompt = ($this->send)($token, 'POST', 'orders', ($this->orderBody)([], 4), 'ord-supply');
    $prompt->assertStatus(422)->assertJsonPath('data.reason', 'supply_confirmation_required');

    ($this->send)($token, 'POST', 'orders', ($this->orderBody)(['supply_from_main' => true], 4), 'ord-supply')->assertCreated();

    expect(SalesOrder::count())->toBe(1);
});

test('an app-update refusal does not poison the queued operation', function () {
    ($this->stock)($this->branch, 10);
    Setting::set('field_min_app_version', '2.0.0');
    $token = ($this->token)(($this->rep)());

    ($this->send)($token, 'POST', 'orders', ($this->orderBody)(), 'ord-426', ['X-App-Version' => '1.0.0'])->assertStatus(426);
    ($this->send)($token, 'POST', 'orders', ($this->orderBody)(), 'ord-426', ['X-App-Version' => '2.1.0'])->assertCreated();

    expect(SalesOrder::count())->toBe(1);
});

test('logging in again between attempts still dedupes the same user\'s write', function () {
    ($this->stock)($this->branch, 10);
    $rep = ($this->rep)();
    $body = ($this->orderBody)();

    ($this->send)(($this->token)($rep), 'POST', 'orders', $body, 'ord-relogin')->assertCreated();
    // Token expired or refreshed on the phone; the queued write goes out again.
    ($this->send)(($this->token)($rep), 'POST', 'orders', $body, 'ord-relogin')->assertCreated();

    expect(SalesOrder::count())->toBe(1);
});

test('two different users sending the same key do not share a response', function () {
    ($this->stock)($this->branch, 10);
    $one = ($this->token)(($this->rep)('one'));
    $two = ($this->token)(($this->rep)('two'));

    ($this->send)($one, 'POST', 'orders', ($this->orderBody)(), 'same-key')->assertCreated();
    ($this->send)($two, 'POST', 'orders', ($this->orderBody)(['customer_phone' => '+966500000078']), 'same-key')->assertCreated();

    expect(SalesOrder::count())->toBe(2);
});

test('a replayed collection records the payment once', function () {
    $customer = Customer::create(['name' => 'عميل', 'phone' => '+966533333333']);
    $invoice = Invoice::create([
        'invoice_number' => 'INV-OFF', 'customer_id' => $customer->id, 'status' => 'sent',
        'subtotal' => 100, 'tax' => 0, 'total' => 100, 'due_amount' => 100,
    ]);
    $admin = User::factory()->create(['is_admin' => true]);
    $token = ($this->token)($admin);

    $body = ['invoice_id' => $invoice->id, 'amount' => 40, 'payment_method' => 'cash'];
    ($this->send)($token, 'POST', 'collections', $body, 'col-1')->assertCreated();
    ($this->send)($token, 'POST', 'collections', $body, 'col-1')->assertCreated();

    expect(Payment::where('invoice_id', $invoice->id)->count())->toBe(1)
        ->and(Payment::where('invoice_id', $invoice->id)->sum('amount'))->toEqual(40);
});

test('without a key a duplicate order is created, and the KPI counts it', function () {
    ($this->stock)($this->branch, 10);
    $token = ($this->token)(($this->rep)());
    $body = ($this->orderBody)();
    $device = ['X-Device-Time' => now()->subMinutes(5)->toIso8601String()];

    // A client bug: two writes of the same device-side order with different keys.
    ($this->send)($token, 'POST', 'orders', $body, 'k-a', $device)->assertCreated();
    ($this->send)($token, 'POST', 'orders', $body, 'k-b', $device)->assertCreated();

    expect(SalesOrder::count())->toBe(2)
        ->and(app(KpiService::class)->duplicateFieldOrders(now()->subDay())['value'])->toBe(1);
});

test('the device clock is stored beside the server clock and the skew is reported', function () {
    ($this->stock)($this->branch, 10);
    $token = ($this->token)(($this->rep)());
    $device = now()->subHours(3);

    $res = ($this->send)($token, 'POST', 'orders', ($this->orderBody)(), 'ord-clock', ['X-Device-Time' => $device->toIso8601String()])
        ->assertCreated();

    expect($res->headers->get('X-Server-Time'))->not->toBeNull()
        ->and($res->headers->get('X-Clock-Skew-Seconds'))->not->toBeNull()
        ->and(SalesOrder::first()->device_created_at)->not->toBeNull();
});
