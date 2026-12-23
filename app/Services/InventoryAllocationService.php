<?php

namespace App\Services;

use App\Models\ProductBatch;
use App\Models\WarehouseInventory;
use Illuminate\Support\Collection;

class InventoryAllocationService
{

    /**
     * Allocate specific serial numbers
     */
    public function allocateSerialNumbers(array $serialNumbers, int $productId, int $warehouseId, ?int $variantId = null): Collection
    {
        $allocations = collect();

        foreach ($serialNumbers as $serialNumber) {
            $serial = \App\Models\ProductSerialNumber::bySerialNumber($serialNumber)
                ->byProduct($productId)
                ->byWarehouse($warehouseId)
                ->inStock()
                ->first();

            if ($serial) {
                $serial->reserve();
                $allocations->push([
                    'serial_id' => $serial->id,
                    'serial_number' => $serial->serial_number,
                    'batch_id' => $serial->batch_id,
                ]);
            }
        }

        return $allocations;
    }

    /**
     * Release allocated inventory
     */
    public function releaseAllocation(array $allocations): void
    {
        // Only serial reservations come through here. Order holds are
        // warehouse-level and are released by the order workflow.
        foreach ($allocations as $allocation) {
            if (isset($allocation['serial_id'])) {
                $serial = \App\Models\ProductSerialNumber::find($allocation['serial_id']);
                if ($serial) {
                    $serial->releaseReservation();
                }
            }
        }
    }

    /**
     * Check if sufficient inventory is available
     */
    public function checkAvailability(int $productId, int $quantity, int $warehouseId, ?int $variantId = null): bool
    {
        $inventory = WarehouseInventory::where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->when($variantId, fn($q) => $q->where('product_variant_id', $variantId))
            ->first();

        if (!$inventory) {
            return false;
        }

        return $inventory->available_stock >= $quantity;
    }

    /**
     * Get total available quantity across all warehouses
     */
    public function getTotalAvailableQuantity(int $productId, ?int $variantId = null): int
    {
        return WarehouseInventory::where('product_id', $productId)
            ->when($variantId, fn($q) => $q->where('product_variant_id', $variantId))
            ->get()
            ->sum(fn($inv) => $inv->available_stock);
    }

    /**
     * Get inventory summary by warehouse
     */
    public function getInventorySummary(int $productId, ?int $variantId = null): Collection
    {
        return WarehouseInventory::where('product_id', $productId)
            ->when($variantId, fn($q) => $q->where('product_variant_id', $variantId))
            ->with(['warehouse', 'batches'])
            ->get()
            ->map(function ($inventory) {
                return [
                    'warehouse_id' => $inventory->warehouse_id,
                    'warehouse_name' => $inventory->warehouse->name,
                    'warehouse_type' => $inventory->warehouse->location_type,
                    'total_quantity' => $inventory->quantity,
                    'available_quantity' => $inventory->available_stock,
                    'reserved_quantity' => $inventory->reserved_quantity,
                    'damaged_quantity' => $inventory->damaged_quantity,
                    'quarantined_quantity' => $inventory->quarantined_quantity,
                    'reorder_point' => $inventory->reorder_point,
                    'is_below_reorder' => $inventory->isBelowReorderPoint(),
                    'batches' => $inventory->batches->where('warehouse_id', $inventory->warehouse_id)->values()->map(function ($batch) {
                        return [
                            'batch_number' => $batch->batch_number,
                            'quantity' => $batch->quantity,
                            'available_quantity' => $batch->available_quantity,
                            'expiry_date' => $batch->expiry_date,
                            'is_expired' => $batch->isExpired(),
                            'is_expiring_soon' => $batch->isExpiringSoon(),
                        ];
                    }),
                ];
            });
    }
}
