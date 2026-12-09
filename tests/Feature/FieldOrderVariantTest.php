<?php

use App\Models\Employee;
use App\Models\InvoiceItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SalesOrder;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseInventory;

/**
 * Field orders name the colour / size / grade that was sold. Warehouse stock is
 * kept per product, so variants of one product share one shelf.
 */
beforeEach(function () {
    $this->branch = Warehouse::create([
        'name' => 'فرع حلب', 'code' => 'WH-ALP', 'location' => 'حلب', 'status' => 'active',
        'is_active' => true, 'is_primary' => false, 'location_type' => Warehouse::TYPE_BRANCH,
    ]);

    $this->seller = User::factory()->create();
    Employee::create([
        'name' => 'بائع', 'email' => 'variant.seller@example.com', 'phone' => '+966500000002',
        'position' => 'مندوب مبيعات', 'department' => 'المبيعات', 'hire_date' => now()->subYear()->toDateString(),
        'salary' => 4000, 'status' => 'نشط', 'user_id' => $this->seller->id, 'warehouse_id' => $this->branch->id,
    ]);

    $this->product = Product::create(['name_ar' => 'بلاط', 'sku' => 'TILE', 'price' => 100, 'cost_price' => 60]);
    $this->white = ProductVariant::create(['product_id' => $this->product->id, 'sku' => 'TILE-W', 'color' => 'أبيض', 'price' => 120, 'cost_price' => 70]);
    $this->grey = ProductVariant::create(['product_id' => $this->product->id, 'sku' => 'TILE-G', 'color' => 'رمادي', 'price' => 0, 'cost_price' => 0]);

    $this->stock = fn (int $qty) => WarehouseInventory::create([
        'warehouse_id' => $this->branch->id, 'product_id' => $this->product->id, 'quantity' => $qty,
        'available_quantity' => $qty, 'reserved_quantity' => 0, 'damaged_quantity' => 0, 'quarantined_quantity' => 0,
    ]);

    $this->order = fn (array $items, array $extra = []) => $this->actingAs($this->seller, 'sanctum')
        ->postJson('/api/v1/field/orders', array_merge([
            'customer_name' => 'عميل', 'customer_phone' => '+966500000019', 'items' => $items,
        ], $extra));
});

test('a line records its variant and is priced from it', function () {
    ($this->stock)(10);

    $res = ($this->order)([['product_id' => $this->product->id, 'product_variant_id' => $this->white->id, 'quantity' => 2]])
        ->assertCreated();

    $line = $res->json('data.lines.0');
    expect($line['product_variant_id'])->toBe($this->white->id)
        ->and($line['sku'])->toBe('TILE-W')
        ->and($line['variant']['color'])->toBe('أبيض')
        ->and($line['unit_price'])->toEqual(120);

    expect(SalesOrder::first()->items()->first()->product_variant_id)->toBe($this->white->id);
});

test('a variant with no price of its own falls back to the product price', function () {
    ($this->stock)(10);

    $res = ($this->order)([['product_id' => $this->product->id, 'product_variant_id' => $this->grey->id, 'quantity' => 1]])
        ->assertCreated();

    expect($res->json('data.lines.0.unit_price'))->toEqual(100);
});

test('a variant of another product is refused', function () {
    ($this->stock)(10);
    $other = Product::create(['name_ar' => 'خلاط', 'sku' => 'MIX', 'price' => 50, 'cost_price' => 30]);
    $foreign = ProductVariant::create(['product_id' => $other->id, 'sku' => 'MIX-1', 'color' => 'كروم', 'price' => 10]);

    ($this->order)([['product_id' => $this->product->id, 'product_variant_id' => $foreign->id, 'quantity' => 1]])
        ->assertStatus(422)->assertJsonPath('success', false);

    expect(SalesOrder::count())->toBe(0);
});

test('variants of one product draw on one shelf', function () {
    ($this->stock)(5);

    // 3 + 3 against 5 on hand: each line alone fits, together they do not.
    ($this->order)([
        ['product_id' => $this->product->id, 'product_variant_id' => $this->white->id, 'quantity' => 3],
        ['product_id' => $this->product->id, 'product_variant_id' => $this->grey->id, 'quantity' => 3],
    ])->assertStatus(422)->assertJsonPath('data.reason', 'insufficient_stock');
});

test('preview reports each variant as its own line', function () {
    ($this->stock)(10);

    $res = $this->actingAs($this->seller, 'sanctum')->postJson('/api/v1/field/orders/preview', ['items' => [
        ['product_id' => $this->product->id, 'product_variant_id' => $this->white->id, 'quantity' => 2],
        ['product_id' => $this->product->id, 'product_variant_id' => $this->grey->id, 'quantity' => 2],
    ]])->assertOk();

    $lines = $res->json('data.sourcing.lines');
    expect($lines)->toHaveCount(2)
        ->and($lines[0]['product_variant_id'])->toBe($this->white->id)
        ->and($lines[0]['product_name'])->toContain('أبيض')
        ->and($lines[1]['branch_available'])->toBe(8);
});

test('the variant reaches the invoice line', function () {
    ($this->stock)(10);

    $id = ($this->order)([['product_id' => $this->product->id, 'product_variant_id' => $this->white->id, 'quantity' => 2]], ['confirm' => true])
        ->assertCreated()->json('data.order.id');

    $this->actingAs($this->seller, 'sanctum')->postJson("/api/v1/field/orders/{$id}/convert-to-invoice")->assertSuccessful();

    expect(InvoiceItem::where('product_id', $this->product->id)->value('product_variant_id'))->toBe($this->white->id);
});

test('a line without a variant behaves as before', function () {
    ($this->stock)(10);

    $res = ($this->order)([['product_id' => $this->product->id, 'quantity' => 2]])->assertCreated();

    expect($res->json('data.lines.0.product_variant_id'))->toBeNull()
        ->and($res->json('data.lines.0.unit_price'))->toEqual(100);
});
