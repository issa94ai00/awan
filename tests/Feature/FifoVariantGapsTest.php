<?php

use App\Models\CycleCount;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseInventory;
use App\Services\Inventory\InventoryService;
use Illuminate\Support\Facades\DB;

/**
 * Gaps in the per-variant FIFO layers (docs/fifo-variant-cost-layers-plan.md):
 * a cycle-count adjustment on a variant line must draw that variant's layers,
 * not the oldest layer of the product.
 */
beforeEach(function () {
    $this->user = User::factory()->operator()->create();
    $this->warehouse = Warehouse::create(['name' => 'Main', 'code' => 'WH-FG', 'is_active' => true]);
    $this->product = Product::factory()->create(['price' => 5, 'cost_price' => 3, 'stock_quantity' => 0]);
    $this->piece = ProductVariant::create(['product_id' => $this->product->id, 'sku' => 'PC-'.uniqid(), 'price' => 3.5, 'cost_price' => 3.15, 'stock_quantity' => 0]);
    $this->box = ProductVariant::create(['product_id' => $this->product->id, 'sku' => 'BX-'.uniqid(), 'price' => 70, 'cost_price' => 63, 'stock_quantity' => 0]);
    $this->inventory = app(InventoryService::class);

    // The box arrives first, so it is the oldest layer of the product.
    $this->inventory->receive($this->product->id, 2, $this->warehouse->id, ['key' => 'r-box', 'unit_cost' => 63, 'source' => 'purchase_receipt', 'cost_variant_id' => $this->box->id]);
    $this->inventory->receive($this->product->id, 10, $this->warehouse->id, ['key' => 'r-piece', 'unit_cost' => 3.15, 'source' => 'purchase_receipt', 'cost_variant_id' => $this->piece->id]);

    $this->count = CycleCount::create([
        'warehouse_id' => $this->warehouse->id,
        'count_number' => 'CC-FG-1',
        'type' => CycleCount::TYPE_FULL,
        'status' => CycleCount::STATUS_COMPLETED,
        'counter_id' => $this->user->id,
        'requires_adjustment' => true,
    ]);
});

test('a cycle-count shortfall on a variant line draws that variant\'s layers, not the oldest', function () {
    $item = $this->count->items()->create([
        'product_id' => $this->product->id,
        'product_variant_id' => $this->piece->id,
        'bin_id' => null,
        'expected_quantity' => 10,
        'counted_quantity' => 9,
        'unit_cost' => 3.15,
    ]);
    $item->calculateVariance();
    expect((int) $item->variance)->toBe(-1);

    $this->count->applyAdjustment($this->user->id);

    $remaining = fn (int $variantId) => (int) DB::table('inventory_cost_layers')
        ->where('product_id', $this->product->id)
        ->where('product_variant_id', $variantId)
        ->sum('remaining_quantity');

    expect($remaining($this->piece->id))->toBe(9);
    expect($remaining($this->box->id))->toBe(2);
    expect((int) WarehouseInventory::where('product_id', $this->product->id)->value('quantity'))->toBe(11);
});
