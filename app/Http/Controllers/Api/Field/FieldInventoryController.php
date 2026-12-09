<?php

namespace App\Http\Controllers\Api\Field;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\StockMovement;
use App\Models\WarehouseInventory;
use App\Services\Field\FieldScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Stock as the field app needs to see it: what is on the shelf here, and what
 * has moved.
 *
 * Every figure comes from `warehouse_inventory`, the same table the WMS and the
 * admin screens read, so a rep and the office never disagree about a quantity.
 * Nothing here writes — stock only ever moves through InventoryService, driven
 * by a document.
 */
class FieldInventoryController extends Controller
{
    /**
     * Stock on hand at a warehouse.
     *
     * `available` is what can actually be sold: quantity less what is reserved
     * for other orders, damaged or quarantined. Selling against `quantity`
     * instead is how two orders end up promising the same unit.
     */
    public function index(Request $request): JsonResponse
    {
        $scope = FieldScope::for($request->user());

        try {
            $warehouseId = $scope->resolveWarehouseId($request->integer('warehouse_id') ?: null);
        } catch (RuntimeException $e) {
            return $this->refuse($e);
        }

        // One place for the filters, so the page and the totals above it are
        // always computed over the same set of rows.
        $available = WarehouseInventory::availableSql();
        $filtered = function ($q) use ($request, $warehouseId, $available) {
            $q->where('warehouse_id', $warehouseId);

            if ($request->filled('search')) {
                $q->whereSearch(['product.name_ar', 'product.name_en', 'product.sku', 'product.barcode'], $request->search);
            }

            // The two filters a rep standing in a warehouse actually needs.
            if ($request->boolean('in_stock_only')) {
                $q->whereRaw("({$available}) > 0");
            }

            if ($request->boolean('low_stock_only')) {
                $q->whereRaw("({$available}) <= COALESCE(reorder_point, 0)");
            }

            // The same three states `stockRow()` reports as `stock_status`.
            match ($request->input('status')) {
                'in' => $q->whereRaw("({$available}) > 0"),
                'out' => $q->whereRaw("({$available}) <= 0"),
                'low' => $q->whereRaw("({$available}) > 0 AND ({$available}) <= COALESCE(reorder_point, 0)"),
                'ok' => $q->whereRaw("({$available}) > COALESCE(reorder_point, 0)"),
                default => null,
            };

            return $q;
        };

        $query = $filtered(WarehouseInventory::query()
            ->with('product:id,sku,name_ar,name_en,price,cost_price,barcode,image_main')
            ->selectRaw('*')
            ->withAvailable());

        $rows = $query->orderByDesc('updated_at')->paginate(min((int) $request->input('per_page', 30) ?: 30, 200));

        return response()->json([
            'success' => true,
            'data' => [
                'warehouse_id' => $warehouseId,
                'items' => collect($rows->items())->map(fn ($row) => $this->stockRow($row))->all(),
                'summary' => $this->summary($filtered, $available),
                'pagination' => $this->pagination($rows),
            ],
        ]);
    }

    /**
     * One product's position across every warehouse the person may see.
     *
     * This is the "can I source it from somewhere else?" question, and it is why
     * the endpoint is not confined to a single warehouse the way the list is.
     *
     * "May see" is wider than "may act on". A rep confined to their branch also
     * sees the main warehouse here, flagged as a supply source, because that is
     * what the shortage prompt on the order screen is built from — a seller
     * cannot sensibly be asked whether to draw on stock they are not allowed to
     * know the size of. It grants nothing: the endpoints that move goods ask
     * FieldScope::warehouseIds(), which still stops at their own branch.
     */
    public function product(Request $request, int $productId): JsonResponse
    {
        $scope = FieldScope::for($request->user());
        $supplyId = $scope->supplyWarehouseId();

        $rows = WarehouseInventory::query()
            ->with(['product:id,sku,name_ar,name_en,price,cost_price,image_main,barcode', 'warehouse:id,name,code,location_type'])
            ->where('product_id', $productId)
            ->whereIn('warehouse_id', $scope->visibleWarehouseIds())
            ->get();

        if ($rows->isEmpty()) {
            return response()->json([
                'success' => true,
                'data' => ['product_id' => $productId, 'total_available' => 0, 'warehouses' => []],
            ]);
        }

        $sellable = fn ($row) => $this->available($row);

        return response()->json([
            'success' => true,
            'data' => [
                'product_id' => $productId,
                'product' => $rows->first()->product,
                // Only what the rep can actually sell. Counting the supply
                // warehouse into this figure would read as "you have this much",
                // which is exactly the confusion the split below exists to avoid.
                'total_available' => $rows
                    ->reject(fn ($r) => (int) $r->warehouse_id === $supplyId)
                    ->sum($sellable),
                'supply_available' => $supplyId
                    ? (int) $rows->where('warehouse_id', $supplyId)->sum($sellable)
                    : 0,
                'warehouses' => $rows->map(fn ($r) => [
                    'warehouse_id' => (int) $r->warehouse_id,
                    'warehouse_name' => $r->warehouse?->name,
                    'quantity' => (int) $r->quantity,
                    'reserved' => (int) $r->reserved_quantity,
                    'available' => $sellable($r),
                    'is_supply_source' => (int) $r->warehouse_id === $supplyId,
                ])->values(),
            ],
        ]);
    }

    /**
     * Movement history — the audit trail of what entered and left.
     *
     * Read straight from `stock_movements`, so it shows every cause: sales,
     * receipts, transfers and manual adjustments alike.
     */
    public function movements(Request $request): JsonResponse
    {
        $scope = FieldScope::for($request->user());

        try {
            $warehouseId = $scope->resolveWarehouseId($request->integer('warehouse_id') ?: null);
        } catch (RuntimeException $e) {
            return $this->refuse($e);
        }

        $query = StockMovement::query()
            ->with(['product:id,sku,name_ar,name_en', 'creator:id,name'])
            ->where('warehouse_id', $warehouseId);

        if ($request->filled('product_id')) {
            $query->where('product_id', $request->integer('product_id'));
        }

        if ($request->filled('movement_type')) {
            $query->where('movement_type', $request->movement_type);
        }

        // The rep's own sales: stock that left against an invoice assigned to
        // them. A sale's movement carries the invoice id in `source`, with
        // `invoice` as its reference.
        if ($request->boolean('mine')) {
            $employeeId = $scope->employee()?->id;

            $query->where('movement_type', StockMovement::TYPE_OUT)
                ->where('reference', 'invoice')
                ->whereIn('source', Invoice::query()
                    ->where('assigned_employee_id', $employeeId ?? 0)
                    ->select(DB::raw('CAST(id AS CHAR)')));
        }

        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }

        // Totals over every movement the filters leave standing, not the page.
        // Sale value is what the rep invoiced for those units: the line's unit
        // price per base unit times the quantity that left.
        $summary = null;
        if ($request->boolean('mine')) {
            $price = "COALESCE((SELECT ii.unit_price / COALESCE(NULLIF(ii.unit_multiplier, 0), 1)"
                ." FROM invoice_items ii WHERE ii.invoice_id = CAST(stock_movements.source AS UNSIGNED)"
                ." AND ii.product_id = stock_movements.product_id LIMIT 1), 0)";

            $agg = (clone $query)->toBase()
                ->selectRaw('COALESCE(SUM(stock_movements.quantity), 0) AS units')
                ->selectRaw('COALESCE(SUM(stock_movements.total_cost), 0) AS cost_value')
                ->selectRaw("COALESCE(SUM(stock_movements.quantity * {$price}), 0) AS sale_value")
                ->selectRaw('COUNT(DISTINCT stock_movements.source) AS invoices')
                ->first();

            $summary = [
                'units' => (int) $agg->units,
                'cost_value' => round((float) $agg->cost_value, 2),
                'sale_value' => round((float) $agg->sale_value, 2),
                'invoices' => (int) $agg->invoices,
            ];
        }

        $rows = $query->latest('id')->paginate(min((int) $request->input('per_page', 30) ?: 30, 200));

        return response()->json([
            'success' => true,
            'data' => [
                'warehouse_id' => $warehouseId,
                'summary' => $summary,
                'movements' => collect($rows->items())->map(fn ($m) => [
                    'id' => $m->id,
                    'product_id' => (int) $m->product_id,
                    'product_name' => $m->product?->name_ar ?? $m->product?->name_en,
                    'sku' => $m->product?->sku,
                    'movement_type' => $m->movement_type,
                    'movement_type_text' => $m->movement_type_text,
                    'quantity' => (int) $m->quantity,
                    'unit_cost' => (float) $m->unit_cost,
                    'total_cost' => (float) $m->total_cost,
                    'reference' => $m->reference,
                    'source' => $m->source,
                    'notes' => $m->notes,
                    'created_by' => $m->creator?->name,
                    'created_at' => $m->created_at?->toDateTimeString(),
                ])->all(),
                'pagination' => $this->pagination($rows),
            ],
        ]);
    }

    /* ------------------------------------------------------------------ */

    /**
     * What the rep standing in the warehouse may sell — the one definition, so
     * the field app and the back office never quote different figures for the
     * same shelf. See WarehouseInventory::availableSql().
     */
    /**
     * Totals for every row the filters leave standing, not just the page.
     * Values are available units times the product's own cost / selling price;
     * a product with no purchase cost is counted in `no_cost_count` instead of
     * silently pulling the cost value down.
     */
    private function summary(\Closure $filtered, string $available): array
    {
        $cost = '(SELECT COALESCE(p.cost_price, 0) FROM products p WHERE p.id = warehouse_inventory.product_id)';
        $price = '(SELECT COALESCE(p.price, 0) FROM products p WHERE p.id = warehouse_inventory.product_id)';
        $reorder = 'COALESCE(warehouse_inventory.reorder_point, 0)';

        $row = $filtered(WarehouseInventory::query())
            ->selectRaw("COUNT(*) AS items")
            ->selectRaw("COALESCE(SUM({$available}), 0) AS units")
            ->selectRaw("COALESCE(SUM(({$available}) * {$cost}), 0) AS cost_value")
            ->selectRaw("COALESCE(SUM(({$available}) * {$price}), 0) AS sale_value")
            ->selectRaw("COALESCE(SUM(CASE WHEN ({$available}) <= 0 THEN 1 ELSE 0 END), 0) AS out_count")
            ->selectRaw("COALESCE(SUM(CASE WHEN ({$available}) > 0 AND ({$available}) <= {$reorder} THEN 1 ELSE 0 END), 0) AS low_count")
            ->selectRaw("COALESCE(SUM(CASE WHEN ({$available}) > {$reorder} THEN 1 ELSE 0 END), 0) AS ok_count")
            ->selectRaw("COALESCE(SUM(CASE WHEN {$cost} <= 0 THEN 1 ELSE 0 END), 0) AS no_cost_count")
            ->toBase()
            ->first();

        return [
            'items' => (int) $row->items,
            'units' => (int) $row->units,
            'cost_value' => round((float) $row->cost_value, 2),
            'sale_value' => round((float) $row->sale_value, 2),
            'out_count' => (int) $row->out_count,
            'low_count' => (int) $row->low_count,
            'ok_count' => (int) $row->ok_count,
            'no_cost_count' => (int) $row->no_cost_count,
        ];
    }

    private function available(WarehouseInventory $row): int
    {
        return $row->available_stock;
    }

    private function stockRow(WarehouseInventory $row): array
    {
        $available = $this->available($row);
        $reorder = (int) ($row->reorder_point ?? 0);

        return [
            'product_id' => (int) $row->product_id,
            'sku' => $row->product?->sku,
            'barcode' => $row->product?->barcode,
            'name' => $row->product?->name_ar ?? $row->product?->name_en,
            'product_image' => $row->product?->image_main ? image_url($row->product->image_main) : null,
            'price' => (float) ($row->product?->price ?? 0),
            'cost_price' => $row->product?->cost_price === null ? null : (float) $row->product->cost_price,
            'quantity' => (int) $row->quantity,
            'reserved' => (int) $row->reserved_quantity,
            'available' => $available,
            'reorder_point' => $reorder,
            // Precomputed so every client shows the same colour for the same row.
            'stock_status' => $available <= 0 ? 'out' : ($available <= $reorder ? 'low' : 'ok'),
            'updated_at' => $row->updated_at?->toDateTimeString(),
        ];
    }

    private function pagination($paginator): array
    {
        return [
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'has_more_pages' => $paginator->hasMorePages(),
        ];
    }

    private function refuse(RuntimeException $e): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $e->getMessage(), 'data' => null], 403);
    }
}
