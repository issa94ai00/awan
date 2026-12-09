<?php

use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\Warehouse;
use App\Models\WarehouseInventory;
use App\Services\InventoryAllocationService;

/**
 * `allocate()` writes the batch hold and the warehouse-level hold together;
 * releasing must undo both, or reserved_quantity leaks and the shelf looks
 * emptier than it is.
 */
test('releasing an allocation frees the batch hold and the warehouse hold', function () {
    $wh = Warehouse::create([
        'name' => 'مستودع الحجز', 'code' => 'WH-AR', 'location' => 'الرياض',
        'status' => 'active', 'is_active' => true, 'location_type' => Warehouse::TYPE_WAREHOUSE,
    ]);
    $product = Product::create(['name_ar' => 'صنف', 'sku' => 'SKU-AR', 'price' => 50, 'cost_price' => 20]);
    WarehouseInventory::create([
        'warehouse_id' => $wh->id, 'product_id' => $product->id,
        'quantity' => 10, 'available_quantity' => 10, 'reserved_quantity' => 0,
        'damaged_quantity' => 0, 'quarantined_quantity' => 0,
    ]);
    $batch = ProductBatch::create([
        'product_id' => $product->id, 'warehouse_id' => $wh->id, 'batch_number' => 'B1',
        'quantity' => 10, 'quantity_reserved' => 0, 'unit_cost' => 20, 'status' => 'available', 'expiry_date' => now()->addYear(),
    ]);

    $svc = app(InventoryAllocationService::class);
    $allocations = $svc->allocate($product->id, 4, $wh->id);

    expect((int) $batch->fresh()->quantity_reserved)->toBe(4);
    expect((int) WarehouseInventory::where('product_id', $product->id)->value('reserved_quantity'))->toBe(4);

    $svc->releaseAllocation($allocations->all());

    expect((int) $batch->fresh()->quantity_reserved)->toBe(0);
    expect((int) WarehouseInventory::where('product_id', $product->id)->value('reserved_quantity'))->toBe(0);
});
