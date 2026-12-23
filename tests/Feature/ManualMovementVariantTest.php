<?php

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\InventoryService;
use Illuminate\Support\Facades\DB;

/**
 * Manual stock movements and WMS movements can name the variant they move, so
 * the cost comes from that variant's layers (plan step 4). Omitting it keeps
 * the old behaviour.
 */
beforeEach(function () {
    $this->admin = User::factory()->create(['is_admin' => true]);
    $this->warehouse = Warehouse::create(['name' => 'Main', 'code' => 'WH-MV', 'is_active' => true]);
    $this->product = Product::factory()->create(['price' => 5, 'cost_price' => 3, 'stock_quantity' => 0]);
    $this->piece = ProductVariant::create(['product_id' => $this->product->id, 'sku' => 'MP-'.uniqid(), 'price' => 3.5, 'cost_price' => 3.15, 'stock_quantity' => 0]);
    $this->box = ProductVariant::create(['product_id' => $this->product->id, 'sku' => 'MB-'.uniqid(), 'price' => 70, 'cost_price' => 63, 'stock_quantity' => 0]);

    $inv = app(InventoryService::class);
    $inv->receive($this->product->id, 2, $this->warehouse->id, ['key' => 'mv-box', 'unit_cost' => 63, 'source' => 'purchase_receipt', 'cost_variant_id' => $this->box->id]);
    $inv->receive($this->product->id, 10, $this->warehouse->id, ['key' => 'mv-piece', 'unit_cost' => 3.15, 'source' => 'purchase_receipt', 'cost_variant_id' => $this->piece->id]);
});

test('a manual issue with a variant draws that variant\'s layers', function () {
    $this->actingAs($this->admin, 'sanctum')->postJson('/api/v1/admin/inventory/movements', [
        'product_id' => $this->product->id,
        'warehouse_id' => $this->warehouse->id,
        'movement_type' => 'out',
        'quantity' => 1,
        'product_variant_id' => $this->piece->id,
        'movement_key' => 'manual-piece-1',
    ])->assertSuccessful();

    $left = fn (int $variantId) => (int) DB::table('inventory_cost_layers')
        ->where('product_id', $this->product->id)->where('product_variant_id', $variantId)->sum('remaining_quantity');

    expect($left($this->piece->id))->toBe(9);
    expect($left($this->box->id))->toBe(2);
});

test('a variant that belongs to another product is refused', function () {
    $other = Product::factory()->create(['price' => 5, 'cost_price' => 3, 'stock_quantity' => 0]);

    $this->actingAs($this->admin, 'sanctum')->postJson('/api/v1/admin/inventory/movements', [
        'product_id' => $other->id,
        'warehouse_id' => $this->warehouse->id,
        'movement_type' => 'out',
        'quantity' => 1,
        'product_variant_id' => $this->piece->id,
        'movement_key' => 'manual-bad-1',
    ])->assertUnprocessable();
});
