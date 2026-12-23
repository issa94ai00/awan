<?php

use App\Models\Employee;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseInventory;

/**
 * Open item from the Awaan POS study: a sales rep (not an admin) confirms a
 * pending order and turns it into an invoice in their own warehouse, and the
 * same action is refused for an order in another warehouse.
 */
beforeEach(function () {
    $this->branch = Warehouse::create([
        'name' => 'فرع حلب', 'code' => 'WH-ALP2', 'location' => 'حلب', 'status' => 'active',
        'is_active' => true, 'is_primary' => false, 'location_type' => Warehouse::TYPE_BRANCH,
    ]);
    $this->other = Warehouse::create([
        'name' => 'فرع دمشق', 'code' => 'WH-DMS2', 'location' => 'دمشق', 'status' => 'active',
        'is_active' => true, 'is_primary' => false, 'location_type' => Warehouse::TYPE_BRANCH,
    ]);

    $this->rep = User::factory()->create(['is_admin' => false]);
    Employee::create([
        'name' => 'مندوب', 'email' => 'flow.rep@example.com', 'phone' => '+966500000077',
        'position' => 'مندوب مبيعات', 'department' => 'المبيعات', 'hire_date' => now()->subYear()->toDateString(),
        'salary' => 4000, 'status' => 'نشط', 'user_id' => $this->rep->id, 'warehouse_id' => $this->branch->id,
    ]);

    $this->product = Product::create(['name_ar' => 'مسمار', 'sku' => 'NAIL-FLOW', 'price' => 50, 'cost_price' => 20]);
    WarehouseInventory::create([
        'warehouse_id' => $this->branch->id, 'product_id' => $this->product->id, 'quantity' => 10,
        'available_quantity' => 10, 'reserved_quantity' => 0, 'damaged_quantity' => 0, 'quarantined_quantity' => 0,
    ]);
});

function flowOrder(object $test): SalesOrder
{
    $res = $test->actingAs($test->rep, 'sanctum')->postJson('/api/v1/field/orders', [
        'customer_name' => 'عميل', 'customer_phone' => '+966500000078',
        'items' => [['product_id' => $test->product->id, 'quantity' => 2]],
    ])->assertCreated();

    return SalesOrder::findOrFail($res->json('data.id') ?? $res->json('data.order.id'));
}

test('a rep confirms a pending order and converts it to an invoice', function () {
    $order = flowOrder($this);

    $this->actingAs($this->rep, 'sanctum')
        ->postJson("/api/v1/field/orders/{$order->id}/transition", ['status' => 'confirmed'])
        ->assertOk();

    // 201 when this call raises the invoice; 200 when confirming already did.
    $res = $this->actingAs($this->rep, 'sanctum')
        ->postJson("/api/v1/field/orders/{$order->id}/convert-to-invoice")
        ->assertSuccessful();

    expect(Invoice::where('id', $res->json('data.id'))->exists())->toBeTrue()
        ->and($res->json('data.invoice_number'))->not->toBeEmpty();
});

test('a rep cannot convert an order that belongs to another warehouse', function () {
    $order = flowOrder($this);
    $order->update(['fulfillment_warehouse_id' => $this->other->id, 'status' => SalesOrder::STATUS_CONFIRMED]);

    $this->actingAs($this->rep, 'sanctum')
        ->postJson("/api/v1/field/orders/{$order->id}/convert-to-invoice")
        ->assertForbidden();
});
