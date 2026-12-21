<?php

use App\Models\Customer;
use App\Models\Employee;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\SalesOrder;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/** ERP-25: collector collects against open invoices; driver proves delivery. */
function fcAdmin(bool $withEmployee = false): User
{
    $user = User::factory()->create(['is_admin' => true]);
    if ($withEmployee) {
        $w = Warehouse::create([
            'name' => 'فرع '.uniqid(), 'code' => 'W-'.uniqid(), 'location' => 'x', 'status' => 'active',
            'is_active' => true, 'is_primary' => false, 'location_type' => Warehouse::TYPE_BRANCH,
        ]);
        Employee::create([
            'name' => 'سائق', 'email' => $user->email, 'phone' => '+9665'.random_int(10000000, 99999999),
            'position' => 'سائق', 'department' => 'التوصيل', 'hire_date' => now()->subYear()->toDateString(),
            'salary' => 3000, 'status' => 'نشط', 'user_id' => $user->id, 'warehouse_id' => $w->id,
        ]);
    }

    return $user;
}

function fcInvoice(float $total = 100): Invoice
{
    $customer = Customer::create(['name' => 'عميل تحصيل', 'phone' => '+966544444444']);

    return Invoice::create([
        'invoice_number' => 'INV-'.uniqid(), 'customer_id' => $customer->id, 'status' => 'sent',
        'subtotal' => $total, 'tax' => 0, 'total' => $total, 'due_amount' => $total,
    ]);
}

it('lists open invoices and records a field collection through the payment recorder', function () {
    $invoice = fcInvoice(100);
    $user = fcAdmin();

    $this->actingAs($user, 'sanctum')->getJson('/api/v1/field/collections/outstanding')
        ->assertOk()->assertJsonPath('data.0.invoice_id', $invoice->id)->assertJsonPath('data.0.outstanding', 100);

    $this->actingAs($user, 'sanctum')->postJson('/api/v1/field/collections', [
        'invoice_id' => $invoice->id, 'amount' => 40, 'payment_method' => 'cash',
    ])->assertCreated();

    expect(Payment::where('invoice_id', $invoice->id)->sum('amount'))->toEqual(40)
        ->and($invoice->refresh()->outstanding())->toEqual(60);
});

it('rejects a collection larger than the balance', function () {
    $invoice = fcInvoice(50);

    $this->actingAs(fcAdmin(), 'sanctum')->postJson('/api/v1/field/collections', [
        'invoice_id' => $invoice->id, 'amount' => 500,
    ])->assertStatus(422);

    expect(Payment::where('invoice_id', $invoice->id)->count())->toBe(0);
});

it('refuses a collection from a user without the collector permission', function () {
    $invoice = fcInvoice();

    $this->actingAs(User::factory()->create(), 'sanctum')->postJson('/api/v1/field/collections', [
        'invoice_id' => $invoice->id, 'amount' => 10,
    ])->assertForbidden();
});

it('needs a signature or photo, and an employee account, for proof of delivery', function () {
    $order = SalesOrder::create([
        'order_number' => 'SO-FC-1', 'customer_id' => fcInvoice()->customer_id, 'status' => SalesOrder::STATUS_SHIPPED,
        'order_date' => now()->toDateString(), 'subtotal' => 10, 'discount' => 0, 'tax' => 0, 'total' => 10, 'currency' => 'SYP',
    ]);

    $this->actingAs(fcAdmin(), 'sanctum')->postJson("/api/v1/field/orders/{$order->id}/proof-of-delivery", [
        'recipient_name' => 'المستلم',
    ])->assertForbidden();

    $this->actingAs(fcAdmin(true), 'sanctum')->postJson("/api/v1/field/orders/{$order->id}/proof-of-delivery", [
        'recipient_name' => 'المستلم',
    ])->assertStatus(422);

    expect($order->refresh()->status)->toBe(SalesOrder::STATUS_SHIPPED);
});

it('stores a delivery proof once and refuses a second one', function () {
    Storage::fake('public');
    $order = SalesOrder::create([
        'order_number' => 'SO-FC-2', 'customer_id' => fcInvoice()->customer_id, 'status' => SalesOrder::STATUS_SHIPPED,
        'order_date' => now()->toDateString(), 'subtotal' => 10, 'discount' => 0, 'tax' => 0, 'total' => 10, 'currency' => 'SYP',
    ]);
    $driver = fcAdmin(true);
    $body = fn () => ['recipient_name' => 'المستلم', 'photo' => UploadedFile::fake()->image('p.jpg')];

    $res = $this->actingAs($driver, 'sanctum')->post("/api/v1/field/orders/{$order->id}/proof-of-delivery", $body(), ['Accept' => 'application/json']);
    $res->assertCreated();
    expect($order->refresh()->status)->toBe(SalesOrder::STATUS_DELIVERED);
    Storage::disk('public')->assertExists($res->json('data.photo_path'));

    $this->actingAs($driver, 'sanctum')->post("/api/v1/field/orders/{$order->id}/proof-of-delivery", $body(), ['Accept' => 'application/json'])
        ->assertStatus(422);
});

it('shows the collector the customer account: unpaid total, overdue invoices, last payment', function () {
    $invoice = fcInvoice(100);
    $invoice->update(['due_date' => now()->subDays(3)->toDateString()]);
    $user = fcAdmin();

    $this->actingAs($user, 'sanctum')->postJson('/api/v1/field/collections', [
        'invoice_id' => $invoice->id, 'amount' => 40, 'payment_method' => 'cash',
    ])->assertCreated();

    $this->actingAs($user, 'sanctum')
        ->getJson("/api/v1/field/collections/customers/{$invoice->customer_id}/account")
        ->assertOk()
        ->assertJsonPath('data.customer.id', $invoice->customer_id)
        ->assertJsonPath('data.outstanding_total', 60)
        ->assertJsonPath('data.open_invoices_count', 1)
        ->assertJsonPath('data.overdue_invoices_count', 1)
        ->assertJsonPath('data.last_payment.amount', 40);
});

it('keeps the customer account behind the collector permission', function () {
    $invoice = fcInvoice();

    $this->actingAs(User::factory()->create(), 'sanctum')
        ->getJson("/api/v1/field/collections/customers/{$invoice->customer_id}/account")
        ->assertForbidden();
});

it('answers 404 for a customer that does not exist', function () {
    $this->actingAs(fcAdmin(), 'sanctum')
        ->getJson('/api/v1/field/collections/customers/999999/account')
        ->assertNotFound();
});
