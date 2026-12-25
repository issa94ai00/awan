<?php

namespace App\Http\Controllers\Api\Field;

use App\Http\Controllers\Controller;
use App\Models\StockMovement;
use App\Models\WarehouseInventory;
use App\Services\Field\FieldScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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

        $query = WarehouseInventory::query()
            ->with('product:id,sku,name_ar,name_en,price,cost_price,barcode')
            ->where('warehouse_id', $warehouseId)
            ->selectRaw('*')
            ->withAvailable();

        if ($request->filled('search')) {
            $query->whereSearch(['product.name_ar', 'product.name_en', 'product.sku', 'product.barcode'], $request->search);
        }

        // The two filters a rep standing in a warehouse actually needs.
        $available = WarehouseInventory::availableSql();

        if ($request->boolean('in_stock_only')) {
            $query->whereRaw("({$available}) > 0");
        }

        if ($request->boolean('low_stock_only')) {
            $query->whereRaw("({$available}) <= COALESCE(warehouse_inventory.reorder_point, 0)");
        }

        if ($request->input('status') === 'out') {
            $query->whereRaw("({$available}) <= 0");
        }

        // Totals for the whole filtered shelf, not just the page on screen.
        $summary = $this->summary(clone $query, $available);

        $rows = $query->orderByDesc('updated_at')->paginate(min((int) $request->input('per_page', 30) ?: 30, 200));

        return response()->json([
            'success' => true,
            'data' => [
                'warehouse_id' => $warehouseId,
                'summary' => $summary,
                'items' => collect($rows->items())->map(fn ($row) => $this->stockRow($row))->all(),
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
            ->with(['product:id,sku,name_ar,name_en,price,cost_price', 'warehouse:id,name,code,location_type'])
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
            ->where('stock_movements.warehouse_id', $warehouseId);

        if ($request->filled('product_id')) {
            $query->where('stock_movements.product_id', $request->integer('product_id'));
        }

        if ($request->filled('movement_type')) {
            $query->where('stock_movements.movement_type', $request->movement_type);
        }

        if ($request->filled('date_from')) {
            $query->whereDate('stock_movements.created_at', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('stock_movements.created_at', '<=', $request->date_to);
        }

        // Sales view: stock that left against sales documents. `mine` narrows
        // it to this rep's own; `sales_only` shows the whole warehouse's sales.
        $summary = null;
        if ($request->boolean('mine') || $request->boolean('sales_only')) {
            $query->where('stock_movements.movement_type', StockMovement::TYPE_OUT)
                ->where('stock_movements.reference', 'sales');

            if ($request->boolean('mine')) {
                $query->where('stock_movements.created_by', $request->user()->id);
            }

            $summary = $this->salesSummary(clone $query);
        }

        $rows = $query->latest('id')->paginate(min((int) $request->input('per_page', 30) ?: 30, 200));

        return response()->json([
            'success' => true,
            'data' => [
                'warehouse_id' => $warehouseId,
                'summary' => $summary,
                'movements' =>collect($rows->items())->map(fn ($m) => [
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

    /**
     * Sales grouped by product or by employee for a date range.
     *
     * `group_by=product|employee`; `mine=1` confines it to the caller's own
     * sales. Same warehouse scope as the movements list.
     */
    public function salesBreakdown(Request $request): JsonResponse
    {
        $scope = FieldScope::for($request->user());

        try {
            $warehouseId = $scope->resolveWarehouseId($request->integer('warehouse_id') ?: null);
        } catch (RuntimeException $e) {
            return $this->refuse($e);
        }

        $group = $request->input('group_by') === 'employee' ? 'employee' : 'product';

        $query = StockMovement::query()
            ->join('products as p', 'p.id', '=', 'stock_movements.product_id')
            ->leftJoin('users as u', 'u.id', '=', 'stock_movements.created_by')
            ->where('stock_movements.warehouse_id', $warehouseId)
            ->where('stock_movements.movement_type', StockMovement::TYPE_OUT)
            ->where('stock_movements.reference', 'sales');

        if ($request->boolean('mine')) {
            $query->where('stock_movements.created_by', $request->user()->id);
        }
        if ($request->filled('date_from')) {
            $query->whereDate('stock_movements.created_at', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->whereDate('stock_movements.created_at', '<=', $request->date_to);
        }

        $summary = $this->salesSummary(clone $query);

        $keyCol = $group === 'employee' ? 'stock_movements.created_by' : 'stock_movements.product_id';
        $labelCol = $group === 'employee' ? 'u.name' : 'COALESCE(p.name_ar, p.name_en)';

        $rows = $query
            ->selectRaw("{$keyCol} as id, MAX({$labelCol}) as label,
                MAX(p.sku) as sku,
                SUM(stock_movements.quantity) as units,
                COUNT(DISTINCT stock_movements.source) as invoices,
                SUM(stock_movements.total_cost) as cost_value,
                SUM(stock_movements.quantity * COALESCE(p.price, 0)) as sale_value")
            ->groupBy($keyCol)
            ->orderByDesc('sale_value')
            ->limit(200)
            ->get()
            ->map(fn ($r) => [
                'id' => $r->id !== null ? (int) $r->id : null,
                'label' => $r->label,
                'sku' => $group === 'product' ? $r->sku : null,
                'units' => (int) $r->units,
                'invoices' => (int) $r->invoices,
                'cost_value' => round((float) $r->cost_value, 2),
                'sale_value' => round((float) $r->sale_value, 2),
            ])->all();

        return response()->json([
            'success' => true,
            'data' => [
                'warehouse_id' => $warehouseId,
                'group_by' => $group,
                'summary' => $summary,
                'rows' => $rows,
            ],
        ]);
    }

    /* ------------------------------------------------------------------ */

    /**
     * What the rep standing in the warehouse may sell — the one definition, so
     * the field app and the back office never quote different figures for the
     * same shelf. See WarehouseInventory::availableSql().
     */
    private function available(WarehouseInventory $row): int
    {
        return $row->available_stock;
    }

    /** Totals for every sale movement the filters leave, not just the page. */
    private function salesSummary($query): array
    {
        $row = $query->getQuery()
            ->cloneWithout(['columns', 'orders'])
            ->cloneWithoutBindings(['select', 'order'])
            ->join('products as p', 'p.id', '=', 'stock_movements.product_id')
            ->selectRaw('COALESCE(SUM(stock_movements.quantity), 0) as units,
                COUNT(DISTINCT stock_movements.source) as invoices,
                COALESCE(SUM(stock_movements.total_cost), 0) as cost_value,
                COALESCE(SUM(stock_movements.quantity * COALESCE(p.price, 0)), 0) as sale_value')
            ->first();

        return [
            'units' => (int) $row->units,
            'invoices' => (int) $row->invoices,
            'cost_value' => round((float) $row->cost_value, 2),
            'sale_value' => round((float) $row->sale_value, 2),
        ];
    }

    private function summary($query, string $available): array
    {
        $row = $query->getQuery()
            ->cloneWithout(['columns', 'orders'])
            ->cloneWithoutBindings(['select', 'order'])
            ->join('products as p', 'p.id', '=', 'warehouse_inventory.product_id')
            ->selectRaw("COUNT(*) as items,
                COALESCE(SUM({$available}), 0) as units,
                COALESCE(SUM(({$available}) * COALESCE(p.cost_price, 0)), 0) as cost_value,
                COALESCE(SUM(({$available}) * COALESCE(p.price, 0)), 0) as sale_value,
                COALESCE(SUM(CASE WHEN ({$available}) <= 0 THEN 1 ELSE 0 END), 0) as out_count,
                COALESCE(SUM(CASE WHEN ({$available}) > 0 AND ({$available}) <= COALESCE(warehouse_inventory.reorder_point, 0) THEN 1 ELSE 0 END), 0) as low_count,
                COALESCE(SUM(CASE WHEN COALESCE(p.cost_price, 0) <= 0 THEN 1 ELSE 0 END), 0) as no_cost_count")
            ->first();

        return [
            'items' => (int) $row->items,
            'units' => (int) $row->units,
            'cost_value' => round((float) $row->cost_value, 2),
            'sale_value' => round((float) $row->sale_value, 2),
            'out_count' => (int) $row->out_count,
            'low_count' => (int) $row->low_count,
            'ok_count' => (int) $row->items - (int) $row->out_count - (int) $row->low_count,
            'no_cost_count' => (int) $row->no_cost_count,
        ];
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
            'price' => (float) ($row->product?->price ?? 0),
            'cost_price' => (float) ($row->product?->cost_price ?? 0),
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
