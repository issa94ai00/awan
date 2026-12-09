<?php

namespace App\Services\Sales;

use App\Models\Expense;
use App\Models\Invoice;
use App\Models\JournalEntryHeader;
use App\Models\PickingList;
use App\Models\PickingListItem;
use App\Models\Product;
use App\Models\PurchaseOrderItem;
use App\Models\RmaRequest;
use App\Models\ProductUnit;
use App\Models\ProductVariant;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\SalesOrderItemAllocation;
use App\Models\SalesOrderRevision;
use App\Models\SalesOrderStatusHistory;
use App\Models\StockMovement;
use App\Models\Warehouse;
use App\Models\WarehouseInventory;
use App\Services\Accounting\LedgerPostingService;
use App\Services\Inventory\InventoryService;
use App\Services\PickingService;
use App\Support\DocumentNumbers;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Owns what actually happens to a sales order as it moves through its stages.
 *
 * The lifecycle used to live inline in SalesOrderController, and it had three
 * problems that this class exists to fix:
 *
 *  - **The books were wrong.** Journal lines were written straight to hardcoded
 *    account ids 1/2/3, which in a real chart of accounts are equity accounts —
 *    so confirming an order debited owners' equity and credited capital.
 *    Everything financial now goes through LedgerPostingService, which resolves
 *    accounts by posting role and refuses to write an unbalanced entry.
 *  - **Stock left too early and without checking.** Confirming issued the full
 *    quantity out of the warehouse with no availability test, so an order for
 *    stock that did not exist drove the position negative and the goods were
 *    gone from inventory while still sitting on the shelf. Confirming now
 *    *reserves*; the stock only leaves at the shipping stage.
 *  - **Nothing recorded the cost.** Revenue was posted, the matching cost of
 *    goods sold was not, so gross profit equalled the whole sale price.
 *
 * Every side effect is keyed on the document that caused it, so replaying a
 * stage — a double-click, a retried request, a repair run — cannot invoice
 * twice, move stock twice, or post an entry twice.
 */
class SalesOrderWorkflowService
{
    /**
     * Legal forward moves. Mirrors `resources/js/utils/sales.js` so the UI never
     * offers a transition the API will reject.
     *
     * @var array<string,string[]>
     */
    public const TRANSITIONS = [
        SalesOrder::STATUS_PENDING => [SalesOrder::STATUS_CONFIRMED, SalesOrder::STATUS_CANCELLED],
        SalesOrder::STATUS_CONFIRMED => [SalesOrder::STATUS_PROCESSING, SalesOrder::STATUS_CANCELLED],
        SalesOrder::STATUS_PROCESSING => [SalesOrder::STATUS_SHIPPED, SalesOrder::STATUS_CANCELLED],
        SalesOrder::STATUS_SHIPPED => [SalesOrder::STATUS_DELIVERED, SalesOrder::STATUS_CANCELLED],
        SalesOrder::STATUS_DELIVERED => [],
        SalesOrder::STATUS_CANCELLED => [],
    ];

    /** Stages at which the goods have already physically left the warehouse. */
    private const SHIPPED_STAGES = [SalesOrder::STATUS_SHIPPED, SalesOrder::STATUS_DELIVERED];

    /**
     * Stages whose lines are rewritten through amendLines, moving the stock and
     * the invoice with them. Delivered is a manager's correction only — the
     * controller keeps sales reps to the stages before it.
     */
    public const AMENDABLE_STAGES = [
        SalesOrder::STATUS_CONFIRMED,
        SalesOrder::STATUS_PROCESSING,
        SalesOrder::STATUS_SHIPPED,
        SalesOrder::STATUS_DELIVERED,
    ];

    /** Stages at which stock is held for the order but has not shipped. */
    private const RESERVED_STAGES = [SalesOrder::STATUS_CONFIRMED, SalesOrder::STATUS_PROCESSING];

    public function __construct(
        private InventoryService $inventory,
        private LedgerPostingService $ledger,
        private PaymentRecorder $payments,
        private PickingService $picking,
        // Moving goods out and posting what they cost is shared with the
        // direct-sale path, so both report the same margin for the same event.
        private GoodsIssueService $goods,
    ) {}

    /* ------------------------------------------------------------------ *
     * Routing — which warehouse should serve this order
     * ------------------------------------------------------------------ */

    /**
     * Per-warehouse coverage for an order, so the operator can see *before*
     * confirming which warehouse can actually fill it.
     *
     * The old flow silently defaulted the warehouse to "the first active one"
     * in a model hook and only discovered the shortfall when confirming blew up
     * mid-transaction. This surfaces the same information up front.
     *
     * @return array{warehouses:array<int,array<string,mixed>>,recommended_warehouse_id:?int,current_warehouse_id:?int}
     */
    public function routingOptions(SalesOrder $order): array
    {
        // Allocations come along because coverage is now measured against each
        // line's planned sources; loading them here keeps the per-warehouse loop
        // below from firing a query per line.
        $order->loadMissing('items.product', 'items.allocations', 'routings');

        $warehouses = Warehouse::query()->where('is_active', true)->orderBy('id')->get();
        $selected = $this->selectedRoutingIds($order) ?? [];

        $rows = $warehouses->map(function (Warehouse $warehouse) use ($order, $selected) {
            $items = $order->items->map(function ($item) use ($warehouse, $order) {
                $required = $item->baseQuantity();
                $available = $this->sellableFor((int) $item->product_id, $warehouse->id, $order);

                return [
                    'product_id' => (int) $item->product_id,
                    'product_name' => $item->product->name_ar ?? $item->product->name_en ?? $item->product->name ?? '#'.$item->product_id,
                    'sku' => $item->product->sku ?? null,
                    'required' => $required,
                    'available' => $available,
                    'shortfall' => max(0, $required - $available),
                ];
            })->values();

            $covered = $items->where('shortfall', 0)->count();
            $total = max(1, $items->count());

            return [
                'warehouse_id' => $warehouse->id,
                'name' => $warehouse->name,
                'code' => $warehouse->code,
                'location_type' => $warehouse->location_type,
                'location_type_text' => $warehouse->location_type_text,
                'items' => $items->all(),
                'covers_all' => $covered === $items->count(),
                'covered_items' => $covered,
                'total_items' => $items->count(),
                'coverage_percentage' => (int) round(($covered / $total) * 100),
                'is_current' => $warehouse->id === (int) $order->fulfillment_warehouse_id,
                // Whether this warehouse is one of the order's chosen routings.
                // `is_current` marks the single owner; an order can be routed
                // through several, and only these may source its lines.
                'is_selected' => in_array($warehouse->id, $selected, true),
            ];
        });

        $recommended = $this->pickWarehouse($order, $order->fulfillment_type, $rows);

        return [
            'warehouses' => $rows->map(fn ($row) => $row + [
                'is_recommended' => $row['warehouse_id'] === $recommended,
            ])->all(),
            'recommended_warehouse_id' => $recommended,
            'current_warehouse_id' => $order->fulfillment_warehouse_id ? (int) $order->fulfillment_warehouse_id : null,
        ];
    }

    /**
     * Chooses the warehouse to serve an order for a given fulfilment type.
     *
     * A pickup is collected in person, so it has to come from somewhere the
     * customer can walk into — a branch — even if a distribution centre holds
     * more stock. Shipping has no such constraint and simply goes to whichever
     * location can cover the most of the order.
     *
     * @param  Collection<int,array<string,mixed>>|null  $rows  precomputed coverage, to avoid recounting
     */
    public function pickWarehouse(SalesOrder $order, ?string $fulfillmentType = null, ?Collection $rows = null): ?int
    {
        $rows ??= collect($this->routingOptions($order)['warehouses']);

        if ($rows->isEmpty()) {
            return null;
        }

        $type = $fulfillmentType ?: $order->fulfillment_type;

        $preferredTypes = $type === SalesOrder::FULFILLMENT_PICKUP
            ? [Warehouse::TYPE_BRANCH]
            : [Warehouse::TYPE_DISTRIBUTION_CENTER, Warehouse::TYPE_WAREHOUSE];

        // The employee handling the order works out of one location; serving from
        // anywhere else means someone has to move the goods first.
        $employeeWarehouseId = $order->assignedEmployee?->warehouse_id;

        return $rows->sortByDesc(function (array $row) use ($preferredTypes, $employeeWarehouseId) {
            $score = 0;

            // Covering the whole order in one place beats every other factor:
            // a split shipment costs more than a slightly worse location.
            if ($row['covers_all']) {
                $score += 1000;
            }

            $score += $row['coverage_percentage'] * 2;

            if ($employeeWarehouseId && $row['warehouse_id'] === (int) $employeeWarehouseId) {
                $score += 120;
            }

            $typeIndex = array_search($row['location_type'], $preferredTypes, true);
            if ($typeIndex !== false) {
                $score += 80 - ($typeIndex * 20);
            }

            return $score;
        })->first()['warehouse_id'] ?? null;
    }

    /* ------------------------------------------------------------------ *
     * Stage moves
     * ------------------------------------------------------------------ */

    /**
     * Moves an order to a stage and performs whatever that stage means
     * commercially. The whole move is one transaction: either the status, the
     * stock and the ledger all move, or none of them do.
     *
     * @return array<string,mixed> what the move actually changed
     */
    public function transitionTo(SalesOrder $order, string $target, array $options = []): array
    {
        return DB::transaction(function () use ($order, $target, $options) {
            // Lock the order first: two operators clicking "ship" at the same
            // moment would otherwise both pass the status check below.
            $order = SalesOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $order->load('items.product');

            $current = (string) $order->status;

            if ($current === $target) {
                return ['changed' => false, 'status' => $current, 'effects' => []];
            }

            $allowed = self::TRANSITIONS[$current] ?? [];
            if (! in_array($target, $allowed, true)) {
                throw new RuntimeException(sprintf(
                    'لا يمكن نقل الطلب من "%s" إلى "%s". الانتقالات المسموحة: %s.',
                    $this->statusLabel($current),
                    $this->statusLabel($target),
                    $allowed ? implode('، ', array_map([$this, 'statusLabel'], $allowed)) : 'لا يوجد'
                ));
            }

            // Cancelling reverses stock and posts reversing entries; a record of
            // that with no stated reason is not much of a record.
            if ($target === SalesOrder::STATUS_CANCELLED && trim((string) ($options['note'] ?? '')) === '') {
                throw new RuntimeException('يرجى ذكر سبب الإلغاء — يُحفظ في سجل مراحل الطلب.');
            }

            $effects = match ($target) {
                SalesOrder::STATUS_CONFIRMED => $this->applyConfirmation($order),
                SalesOrder::STATUS_PROCESSING => $this->applyProcessing($order),
                SalesOrder::STATUS_SHIPPED => $this->applyShipment($order, $options),
                SalesOrder::STATUS_DELIVERED => $this->applyDelivery($order, $options),
                SalesOrder::STATUS_CANCELLED => $this->applyCancellation($order, $current),
                default => [],
            };

            // Handing the order to whoever owns the next stage. Routing it with
            // the move keeps "who is doing this now" attached to the stage that
            // needs doing, rather than to whoever happened to raise the order.
            if (! empty($options['assigned_employee_id'])) {
                $order->assigned_employee_id = (int) $options['assigned_employee_id'];
                $effects['assigned_employee_id'] = $order->assigned_employee_id;
            }

            $order->status = $target;
            $order->save();

            $this->recordHistory($order, $current, $target, $options['note'] ?? null, $effects);

            return [
                'changed' => true,
                'from' => $current,
                'status' => $target,
                'effects' => $effects,
            ];
        });
    }

    /**
     * Confirmation: the sale is committed.
     *
     * Stock is held rather than removed — the goods are still on the shelf until
     * someone ships them — and the revenue side of the books is recorded, since
     * the customer now owes us for the order.
     */
    private function applyConfirmation(SalesOrder $order): array
    {
        $this->assertHasItems($order);

        // Where the goods come from is settled here, against the stock as it
        // stands, and recorded on the lines before anything is held.
        $routing = $this->planSourcing($order);
        $warehouseId = $routing['warehouse_id'];

        $order->fulfillment_warehouse_id = $warehouseId;

        $this->assertCanCover($order, (int) $warehouseId);
        $this->reserveAll($order, (int) $warehouseId);

        // Whether this confirmation is what raised the invoice decides whether
        // it is also what should charge the customer. Legacy rows that somehow
        // already carry an invoice (older storefront path) must not be billed
        // twice; new drafts never have one until this moment.
        $invoiceExisted = $this->existingInvoice($order) !== null;

        $invoice = $this->ensureInvoice($order);

        $this->ledger->postInvoice($invoice);

        if (! $invoiceExisted) {
            $order->customer?->updateBalance((float) $order->total);
        }

        $order->confirmed_at = now();

        $effects = [
            'reserved_warehouse_id' => (int) $warehouseId,
            // What the routing decided, so the stage history says which
            // warehouses served the order and with how much each — an order
            // that quietly split is otherwise indistinguishable from one that
            // did not.
            'routing' => $routing,
            'invoice_id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'journal_posted' => true,
        ];

        // Confirming is the moment the warehouses are told to go and get the
        // goods, so the picking lists are raised here rather than being a
        // separate thing somebody has to remember. One per warehouse the order
        // is routed to, each naming only its own share — an order split across
        // two buildings is two picking jobs, not one.
        //
        // Guarded: a picking problem — no bins mapped, a warehouse
        // misconfigured — must not undo a committed sale, and the missing lists
        // are reported instead.
        try {
            $lists = $this->picking->createPickingListsForPlan(
                $order,
                $this->pickingPlanFor($order, (int) $warehouseId)
            );

            $effects['picking_lists'] = collect($lists)
                ->map(fn ($list, $whId) => [
                    'warehouse_id' => (int) $whId,
                    'list_number' => $list->list_number,
                ])->values()->all();
        } catch (\Throwable $e) {
            $effects['picking_list_error'] = $e->getMessage();
            report($e);
        }

        return $effects;
    }

    /** Picking has started. Nothing financial happens; the reservation stands. */
    private function applyProcessing(SalesOrder $order): array
    {
        return ['reservation_held' => true];
    }

    /**
     * Shipment: the goods physically leave. This is the point where inventory
     * actually falls and the cost of the sale is recognised against the revenue
     * that was booked at confirmation.
     */
    private function applyShipment(SalesOrder $order, array $options): array
    {
        $this->assertHasItems($order);

        $warehouseId = (int) $order->fulfillment_warehouse_id;
        if (! $warehouseId) {
            throw new RuntimeException('لا يمكن شحن طلب بدون مستودع تنفيذ.');
        }

        // Settled before any stock moves. If the picking record contradicts what
        // is about to ship — a line found short on the shelf — this throws and
        // the whole transition rolls back, so nothing leaves the warehouse
        // against a count that was never confirmed. Picking itself moves no
        // stock; the issue below remains the only place inventory leaves.
        $pickingEffects = [];
        try {
            $picked = $this->picking->completeForShipment($order);
            if ($picked) {
                $pickingEffects['picking_list_number'] = $picked->list_number;
                $pickingEffects['picking_list_status'] = $picked->status;
            }
        } catch (\Exception $e) {
            throw new RuntimeException($e->getMessage());
        }

        $issued = $this->issueOrderGoods($order, $warehouseId, 'so_cogs:'.$order->id, consumeReserved: true);
        $movements = $issued['movements'];
        $cost = $issued['cost'];

        $order->shipped_at = now();

        if (! empty($options['tracking_number'])) {
            $order->tracking_number = $options['tracking_number'];
        }
        if (! empty($options['carrier'])) {
            $order->carrier = $options['carrier'];
        }

        $this->syncInvoiceStatus($order, Invoice::STATUS_SHIPPED);

        return $pickingEffects + [
            'stock_movements' => $movements,
            'cost_of_goods_sold' => round($cost, 5),
        ];
    }

    /**
     * Moves an order's goods out from wherever each line is planned to come
     * from and posts their cost under the given key. Shared by shipping and by
     * amending an order that has already shipped, which passes its own
     * movement prefix: the keys are per product and warehouse, and the
     * shipment's would make the amendment's issue look like a repeat.
     *
     * @return array{movements: list<int>, cost: float}
     */
    private function issueOrderGoods(SalesOrder $order, int $warehouseId, string $postingKey, bool $consumeReserved, string $movementPrefix = 'SO'): array
    {
        $order->loadMissing('items.allocations');

        // Flattened to (product, warehouse, quantity) lines so the shared issue
        // can move the stock and post its cost. A line may be filled from
        // several places — part from the seller's own stock, the rest from the
        // main warehouse. Where a plan exists it decides the sources; a line
        // without one ships whole from the order's fulfilment warehouse.
        $lines = [];
        // Which sources each line drew on, kept so the cost that comes back can
        // be put on the line it belongs to rather than only on the ledger.
        $sourcesByItem = [];

        foreach ($order->items as $item) {
            $sourcesByItem[$item->id] = [];

            foreach ($this->shipmentSourcesFor($item, $warehouseId) as $sourceWarehouseId => $quantity) {
                if ($quantity <= 0) {
                    continue;
                }

                $sourcesByItem[$item->id][(int) $sourceWarehouseId] = (int) $quantity;

                $lines[] = [
                    'product_id' => (int) $item->product_id,
                    'product_variant_id' => $item->product_variant_id ? (int) $item->product_variant_id : null,
                    'quantity' => (int) $quantity,
                    'warehouse_id' => (int) $sourceWarehouseId,
                    'unit_cost' => (float) ($item->product->cost_price ?? 0),
                    // Keyed per source as well as per product: a split line
                    // writes one movement per warehouse, and sharing a key would
                    // make the second look like a repeat of the first.
                    'movement_key' => $this->lineMovementKey($movementPrefix, $order, $item, (int) $sourceWarehouseId),
                ];
            }
        }

        // The same code the direct-sale path uses. Keeping one implementation of
        // "move the goods and post what they cost" is what stops the two paths
        // drifting into reporting different margins for the same event.
        $issued = $this->goods->issueAndPostCost(
            lines: $lines,
            postingKey: $postingKey,
            label: 'طلب بيع '.$order->order_number,
            reference: $order,
            currency: $order->currency,
            reason: 'إخراج مخزون لطلب بيع رقم '.$order->order_number,
            // The units were held at confirmation; shipping spends that hold
            // rather than demanding fresh availability. An amendment of a
            // shipped order holds nothing and takes from what is free.
            consumeReserved: $consumeReserved,
            movementReference: 'sales_order',
            movementSource: $order->id,
        );

        $movements = $issued['movements'];
        $cost = $issued['cost'];

        $this->recordLineCosts($order, $sourcesByItem, $issued['cost_by_key'] ?? [], $movementPrefix);

        // Warehouse stock moved per product above; the variant's own count
        // follows so the store and the next order see the size that left.
        foreach ($order->items as $item) {
            ProductVariant::adjustStockCount($item->product_variant_id, -array_sum($sourcesByItem[$item->id] ?? []));
        }

        // A shipment with items but no OUT movements means the stock settlement
        // never ran — status alone would say the goods left while the shelves
        // still showed them. Refuse rather than leave the two records disagreeing.
        $expectedUnits = (int) $order->items->sum(fn ($item) => (int) $item->quantity);
        if ($expectedUnits > 0 && $movements === []) {
            throw new RuntimeException(
                'تعذّر تسجيل حركات المخزون عند الشحن. لم تُخصم الكمية المحجوزة — أعد المحاولة أو راجع أرصدة المستودع.'
            );
        }

        // The plan is spent: each allocation is now fulfilled rather than left
        // pending forever after the goods have left.
        foreach ($order->items as $item) {
            foreach ($item->allocations as $allocation) {
                if ($allocation->status !== SalesOrderItemAllocation::STATUS_FULFILLED) {
                    $allocation->update(['status' => SalesOrderItemAllocation::STATUS_FULFILLED]);
                }
            }
        }

        return ['movements' => $movements, 'cost' => $cost];
    }

    /* ------------------------------------------------------------------ *
     * Routing at confirmation
     * ------------------------------------------------------------------ */

    /**
     * Decides where an order's goods actually come from, and records it.
     *
     * Routing used to be settled when the order was *created*: the warehouse
     * defaulted to the lowest-numbered active one — the main warehouse — before
     * anybody had looked at the stock. Confirmation then found the field already
     * filled and never re-considered it, so an order for goods only a branch
     * held was pinned to the main warehouse and refused for lack of them, and an
     * order that no single warehouse could fill was refused outright rather than
     * split. The decision belongs here, where the figures are known.
     *
     * Four outcomes, in order of preference:
     *
     *   - lines that already carry a plan keep it — that is a decision somebody
     *     made, whether in the field app or on the sourcing screen
     *   - one warehouse that can cover everything serves the whole order, which
     *     is one pick and one shipment
     *   - failing that the order is split, and every line records its sources so
     *     the hold, the picking lists, the movements and any return all follow
     *     the goods rather than the order's label
     *   - nothing that can cover it at all is refused, naming the true shortfall
     *
     * @return array{warehouse_id:int,split:bool,sources:array<int,int>}
     */
    private function planSourcing(SalesOrder $order): array
    {
        $order->loadMissing('items.product', 'items.allocations');

        // Lines the field app or the sourcing screen already routed. Their
        // quantities are fixed; they only matter here for the stock they will
        // consume out from under whatever is still to be planned.
        $unplanned = $order->items->filter(fn ($item) => $item->allocations->isEmpty());

        $free = $this->availabilityLedger($order);

        if ($unplanned->isEmpty()) {
            return $this->routingResult($order, $this->plannedSources($order));
        }

        $candidates = $this->sourceCandidates($order);

        if ($candidates->isEmpty()) {
            throw new RuntimeException(
                $order->fulfillment_type === SalesOrder::FULFILLMENT_PICKUP
                    ? 'لا يوجد فرع نشط يمكن للعميل الاستلام منه. غيّر نوع التنفيذ إلى شحن.'
                    : 'لا يوجد مستودع نشط يمكن توجيه الطلب إليه.'
            );
        }

        // Two lines of the same product draw on one shelf, so they are weighed
        // together — separately, each would look affordable while the pair is not.
        $needed = [];
        foreach ($unplanned as $item) {
            $needed[(int) $item->product_id] = ($needed[(int) $item->product_id] ?? 0) + $item->baseQuantity();
        }

        $single = $candidates->first(function (Warehouse $warehouse) use ($needed, $free) {
            foreach ($needed as $productId => $quantity) {
                if ($free($warehouse->id, $productId) < $quantity) {
                    return false;
                }
            }

            return true;
        });

        if ($single) {
            if (! $order->fulfillment_warehouse_id) {
                // Nobody had routed it, so the warehouse that can fill it becomes
                // the order's own and the lines need no allocations — an
                // unplanned line ships from the order's warehouse by definition.
                $order->fulfillment_warehouse_id = $single->id;
            } elseif ((int) $order->fulfillment_warehouse_id !== $single->id) {
                // The order belongs to a branch that cannot fill it — an empty
                // shelf, a seller ordering against the main warehouse's stock.
                // The goods come from elsewhere and the lines say so; the order
                // stays with the branch that took it. Moving the order instead
                // would drop it out of that branch's list and hand a customer's
                // own salesperson's work to another building.
                $this->splitAcross($unplanned, collect([$single]), $free);
                $order->load('items.allocations');
            }

            return $this->routingResult($order, $this->plannedSources($order));
        }

        // Collecting in person happens at one counter. Splitting a pickup would
        // ask the customer to drive to two buildings for one order, so it is
        // refused and the operator decides — ship it, or reduce the quantity.
        if ($order->fulfillment_type === SalesOrder::FULFILLMENT_PICKUP) {
            throw new RuntimeException(
                'لا يوجد فرع واحد يغطي كامل الطلب، ولا يمكن تقسيم طلب استلام من الفرع على أكثر من مستودع. '
                .'غيّر نوع التنفيذ إلى شحن، أو عدّل الكميات.'
            );
        }

        $this->splitAcross($unplanned, $candidates, $free);

        $order->load('items.allocations');

        return $this->routingResult($order, $this->plannedSources($order));
    }

    /**
     * Draws each line from the warehouses that hold it, best source first, and
     * writes the result to the line.
     *
     * @param  Collection<int,SalesOrderItem>  $items
     * @param  Collection<int,Warehouse>  $candidates
     * @param  callable(int,int):int  $free  units of a product a warehouse can still give
     */
    private function splitAcross($items, Collection $candidates, callable $free): void
    {
        $short = [];

        foreach ($items as $item) {
            // Shares are counted in the line's unit — a box comes whole from
            // one warehouse — while the ledger counts base units.
            $factor = $item->stockFactor();
            $remaining = (int) $item->quantity;
            $shares = [];

            foreach ($candidates as $warehouse) {
                if ($remaining <= 0) {
                    break;
                }

                $take = min($remaining, intdiv($free($warehouse->id, (int) $item->product_id), $factor));
                if ($take <= 0) {
                    continue;
                }

                // Taken off the running total as well as the shelf, so the next
                // line of the same product cannot be promised the same units.
                $free($warehouse->id, (int) $item->product_id, -$take * $factor);
                $shares[$warehouse->id] = $take;
                $remaining -= $take;
            }

            if ($remaining > 0) {
                // Nothing is recorded for a line that cannot be filled, so the
                // units it had provisionally taken go back on the shelf. Left
                // taken, they would make the *next* line look shorter than it is
                // and the message would name a shortfall that does not exist.
                foreach ($shares as $warehouseId => $quantity) {
                    $free((int) $warehouseId, (int) $item->product_id, $quantity * $factor);
                }

                $short[] = sprintf(
                    '%s (ناقص %d من أصل %d في كل المستودعات)',
                    $item->product->name_ar ?? $item->product->name ?? ('#'.$item->product_id),
                    $remaining,
                    (int) $item->quantity
                );

                continue;
            }

            foreach ($shares as $warehouseId => $quantity) {
                $item->allocations()->create([
                    'warehouse_id' => (int) $warehouseId,
                    'quantity' => (int) $quantity,
                    'status' => SalesOrderItemAllocation::STATUS_PENDING,
                ]);
            }
        }

        if ($short) {
            // Reported against the whole network rather than one building: the
            // per-warehouse message sent the operator to check a shelf that was
            // never going to be the answer.
            throw new RuntimeException('الرصيد غير كافٍ في أي مستودع: '.implode('، ', $short).'.');
        }
    }

    /**
     * Warehouses this order may draw on, best first.
     *
     * The order's own warehouse leads — it is either what an operator chose or
     * where the seller who raised the order stands, and serving from anywhere
     * else means moving goods first. After that: the seller's branch, the main
     * warehouse, then whoever is left.
     *
     * @return Collection<int,Warehouse>
     */
    private function sourceCandidates(SalesOrder $order): Collection
    {
        $warehouses = Warehouse::query()->where('is_active', true)->get();

        // A deliberate routing outranks the automatic plan. Confirming an order
        // routed to two branches must not quietly pull the shortfall from a
        // third warehouse nobody chose — that is the automatic behaviour the
        // routing selection exists to override.
        $selected = $this->selectedRoutingIds($order);
        if ($selected !== null) {
            $warehouses = $warehouses->whereIn('id', $selected);
        }

        // A pickup has to be collectable, so only places a customer can walk
        // into count — unless the operator already named somewhere themselves.
        if ($order->fulfillment_type === SalesOrder::FULFILLMENT_PICKUP) {
            $warehouses = $warehouses->filter(
                fn (Warehouse $w) => $w->location_type === Warehouse::TYPE_BRANCH
                    || $w->id === (int) $order->fulfillment_warehouse_id
            );
        }

        $preferred = (int) $order->fulfillment_warehouse_id;
        $employeeWarehouseId = (int) ($order->assignedEmployee?->warehouse_id ?? 0);

        return $warehouses->sortBy([
            fn (Warehouse $a, Warehouse $b) => ($b->id === $preferred) <=> ($a->id === $preferred),
            fn (Warehouse $a, Warehouse $b) => ($b->id === $employeeWarehouseId) <=> ($a->id === $employeeWarehouseId),
            fn (Warehouse $a, Warehouse $b) => ((bool) $b->is_primary) <=> ((bool) $a->is_primary),
            fn (Warehouse $a, Warehouse $b) => $a->id <=> $b->id,
        ])->values();
    }

    /**
     * What this order asks for that the network cannot supply, line by line.
     *
     * Read-only, and deliberately separate from the reservation: confirming an
     * order that cannot be covered used to end at a sentence — "الرصيد غير كافٍ
     * في أي مستودع: …" — leaving the operator to read the product names out of
     * an error string and retype them into a purchase order. The same figures
     * are worth returning as data so the shortfall can be turned into an order
     * to a supplier without anyone transcribing anything.
     *
     * Availability is drawn from a running pool per product, so two lines of the
     * same item cannot both be told the same units are free — which would report
     * a shortfall smaller than the one the reservation will actually hit.
     *
     * @return list<array<string, mixed>>
     */
    public function stockShortages(SalesOrder $order): array
    {
        $order->loadMissing('items.product.variants', 'items.variant');

        $candidates = $this->sourceCandidates($order);
        $pool = [];
        $shortages = [];

        foreach ($order->items as $item) {
            $productId = (int) $item->product_id;
            if ($productId <= 0) {
                continue;
            }

            if (! array_key_exists($productId, $pool)) {
                $pool[$productId] = $candidates->sum(
                    fn (Warehouse $warehouse) => $this->sellableFor($productId, $warehouse->id, $order)
                );
            }

            // In base units: the shortfall becomes a purchase line, and
            // suppliers sell the base unit.
            $required = $item->baseQuantity();
            $available = (int) $pool[$productId];
            $covered = min($required, $available);

            // Spent whether or not this line was fully covered, so the next line
            // of the same product sees what is genuinely left.
            $pool[$productId] = $available - $covered;

            $shortfall = $required - $covered;
            if ($shortfall <= 0) {
                continue;
            }

            $product = $item->product;
            // A line sold before sizes were tracked may still name its size;
            // read it back the way the purchase draft does.
            $variant = $item->variant ?: ($product ? $this->variantNamedBy($product, $item->description) : null);
            $hasSizes = (bool) $product?->variants->isNotEmpty();
            $needsVariant = $hasSizes && ! $variant;

            $shortages[] = [
                'product_id' => $productId,
                // The size too, so the purchase line buys the one that was sold.
                'product_variant_id' => $variant?->id,
                'needs_variant' => $needsVariant,
                'sold_as' => $needsVariant ? $this->sizeSuffixOf($product, $item->description) : null,
                // A variant line's stored name says which size; the product's does not.
                'name' => ($variant ? $item->description : null)
                    ?: ($product?->name_ar ?: ($product?->name_en ?: ('#'.$productId))),
                'sku' => $variant?->sku ?: $product?->sku,
                'required' => $required,
                'available' => $covered,
                'shortfall' => $shortfall,
                // What to put on the purchase order. The shortfall itself: buying
                // more is a stocking decision the buyer makes, not one to assume.
                'suggested_quantity' => $shortfall,
                'unit_price' => $product
                    ? $this->lastPurchasePriceFor($product, $variant)
                    : $this->lastPurchasePrice($productId, null),
                'sale_price' => round((float) $item->unit_price / $item->stockFactor(), 5),
                // Enough for the purchase screen's picker to label the line.
                'product' => $product ? $product->only(['id', 'name_ar', 'name_en', 'sku', 'price', 'cost_price']) + ['has_variants' => $hasSizes] : null,
                'variant' => $variant?->only(['id', 'sku', 'size', 'color', 'price', 'cost_price']),
            ];
        }

        return $shortages;
    }

    /**
     * The price to suggest on a purchase order line.
     *
     * The most recent price actually paid to a supplier beats the catalogue
     * cost, which is often stale or never filled in; the buyer can still change
     * it. Zero rather than a guess when the product has never been bought.
     */
    private function lastPurchasePrice(int $productId, ?Product $product): float
    {
        $lastPaid = PurchaseOrderItem::query()
            ->where('product_id', $productId)
            ->latest('id')
            ->value('unit_price');

        if ($lastPaid !== null && (float) $lastPaid > 0) {
            return round((float) $lastPaid, 5);
        }

        return round((float) ($product?->cost_price ?? 0), 5);
    }

    /**
     * A purchase order with the same lines as this sales order, to prefill the
     * purchase screen — buying in what a customer ordered, whether or not the
     * stock could cover it today (unlike stockShortages, which asks only for
     * what is missing).
     *
     * Each line carries what it sells at as its sale price and the last price
     * paid for it (that size first) as its cost. Nothing is written; the buyer
     * picks the supplier and saves.
     *
     * @return array{sales_order: array<string,mixed>, items: list<array<string,mixed>>}
     */
    public function purchaseDraft(SalesOrder $order): array
    {
        $order->loadMissing('customer', 'items.product.variants', 'items.variant');

        $items = $this->purchaseDraftLines($order->items, fn (SalesOrderItem $item) => $item->description);

        return [
            'sales_order' => [
                'id' => $order->id,
                'order_number' => $order->order_number,
                'status' => $order->status,
                'customer_name' => $order->customer?->name,
                'expected_delivery' => $order->expected_delivery?->format('Y-m-d'),
                'notes' => $order->notes,
            ],
            'items' => $items,
        ];
    }

    /**
     * The same draft from a sales invoice: every line it sold, for a purchase
     * order raised against the invoice rather than an order.
     *
     * @return array{invoice: array<string,mixed>, items: list<array<string,mixed>>}
     */
    public function invoicePurchaseDraft(Invoice $invoice): array
    {
        $invoice->loadMissing('customer', 'salesOrder', 'items.product.variants', 'items.variant');

        return [
            'invoice' => [
                'id' => $invoice->id,
                'invoice_number' => $invoice->invoice_number,
                'status' => $invoice->status,
                'customer_name' => $invoice->customer?->name,
                'sales_order_id' => $invoice->sales_order_id,
                'order_number' => $invoice->salesOrder?->order_number,
                'notes' => $invoice->notes,
            ],
            'items' => $this->purchaseDraftLines($invoice->items, fn ($item) => $item->product_name),
        ];
    }

    /**
     * Sale lines as purchase lines: the size sold, what it sold at, and the
     * last price paid for it as the cost. One line per product and size, the
     * way the purchase screen holds them.
     *
     * A line sold before sizes were tracked names no variant, though its
     * stored name may still say which size went — "reducer - 8\" × 6\"". That
     * size is read back from the name when it names exactly one of the
     * product's sizes; otherwise the line is flagged for the buyer to choose
     * one, and lines with different names stay apart rather than merging
     * two sizes into one quantity.
     *
     * @param  iterable<\Illuminate\Database\Eloquent\Model>  $lines
     * @param  callable(\Illuminate\Database\Eloquent\Model): ?string  $storedName
     * @return list<array<string,mixed>>
     */
    private function purchaseDraftLines(iterable $lines, callable $storedName): array
    {
        $out = [];

        foreach ($lines as $item) {
            $product = $item->product;
            if ((int) $item->product_id <= 0 || ! $product) {
                continue;
            }

            $name = $storedName($item) ?: $product->name_ar;
            $variant = $item->variant ?: $this->variantNamedBy($product, $name);
            $hasSizes = $product->variants->isNotEmpty();
            $needsVariant = $hasSizes && ! $variant;
            $key = $product->id.':'.($variant?->id ?? 0).($needsVariant ? ':'.$name : '');

            // An invoice may sell one size on two lines; the purchase screen
            // refuses a product twice, so they become one line.
            // Bought in base units: a line sold by the kilo is bought by the gram.
            if (isset($out[$key])) {
                $out[$key]['quantity'] += $item->baseQuantity();

                continue;
            }

            $out[$key] = [
                'product_id' => (int) $item->product_id,
                'product_variant_id' => $variant?->id,
                'product_name' => $variant ? $variant->displayName($product->name_ar) : $name,
                'quantity' => $item->baseQuantity(),
                'unit_price' => $this->lastPurchasePriceFor($product, $variant),
                'sale_price' => round((float) $item->unit_price / $item->stockFactor(), 5),
                // The product has sizes but the line does not say which: the
                // buyer picks one, helped by what the sale called it.
                'needs_variant' => $needsVariant,
                'sold_as' => $needsVariant ? $this->sizeSuffixOf($product, $name) : null,
                // Enough for the purchase screen's picker to label the line.
                'product' => $product->only(['id', 'name_ar', 'name_en', 'sku', 'price', 'cost_price']) + ['has_variants' => $hasSizes],
                'variant' => $variant?->only(['id', 'sku', 'size', 'color', 'price', 'cost_price']),
            ];
        }

        return array_values($out);
    }

    /**
     * The one size of the product that a stored line name points at, or
     * null: a name naming no size, a size the product no longer has, or two
     * sizes at once leaves the choice to the buyer.
     */
    public function variantNamedBy(Product $product, ?string $name): ?ProductVariant
    {
        $suffix = $this->sizeSuffixOf($product, $name);
        if ($suffix === null || $product->variants->isEmpty()) {
            return null;
        }

        // "8\" × 6\" - 8\" × 6\"": older lines repeated the label, so each
        // dash-separated part is tried on its own.
        $parts = collect(preg_split('/\s+[-–—]\s+/u', $suffix))
            ->map(fn ($part) => $this->sizeKey($part))
            ->filter()
            ->unique();

        $matches = $product->variants->filter(function (ProductVariant $variant) use ($parts) {
            $keys = collect([$variant->label, $variant->size, $variant->sku])
                ->map(fn ($value) => $this->sizeKey($value))
                ->filter();

            return $parts->intersect($keys)->isNotEmpty();
        });

        return $matches->count() === 1 ? $matches->first() : null;
    }

    /**
     * Gives invoice lines that lost their size back the name their order line
     * had, in memory only, for display.
     *
     * Orders converted from quotes carried the size in the line description
     * but no variant, and the invoice then stored the bare product name, so
     * its print could not tell "elbow - 32 mm" from "elbow - 63 mm" while the
     * order's print could. Lines are matched on product, quantity and price;
     * anything ambiguous is left as it is.
     */
    public function nameLinesFromOrder(\App\Models\Invoice $invoice): void
    {
        if (! $invoice->sales_order_id || ! $invoice->relationLoaded('items')) {
            return;
        }

        $loose = $invoice->items->filter(fn ($line) => ! $line->product_variant_id
            && $line->product
            && $this->sizeSuffixOf($line->product, $line->product_name) === null);
        if ($loose->isEmpty()) {
            return;
        }

        $orderLines = SalesOrderItem::where('sales_order_id', $invoice->sales_order_id)
            ->whereIn('product_id', $loose->pluck('product_id')->unique())
            ->get(['product_id', 'description', 'quantity', 'unit_price']);

        foreach ($loose as $line) {
            $names = $orderLines
                ->filter(fn ($o) => (int) $o->product_id === (int) $line->product_id
                    && (float) $o->quantity === (float) $line->quantity
                    && abs((float) $o->unit_price - (float) $line->unit_price) < 0.00001
                    && $this->sizeSuffixOf($line->product, $o->description) !== null)
                ->pluck('description')
                ->unique();

            if ($names->count() === 1) {
                $line->product_name = $names->first();
            }
        }
    }

    /** What follows the product's name in a stored line name — the size it was sold as — or null. */
    private function sizeSuffixOf(Product $product, ?string $name): ?string
    {
        $name = trim((string) $name);
        foreach (array_filter([$product->name_ar, $product->name_en]) as $base) {
            $base = trim((string) $base);
            if ($base !== '' && mb_stripos($name, $base) === 0 && mb_strlen($name) > mb_strlen($base)) {
                $rest = trim(preg_replace('/^\s*[-–—]\s*/u', '', mb_substr($name, mb_strlen($base))));

                return $rest !== '' ? $rest : null;
            }
        }

        return null;
    }

    /** A size label as compared: case, spacing and the ×/x and quote glyphs set aside. */
    private function sizeKey(?string $value): string
    {
        $value = mb_strtolower(trim((string) $value));
        $value = str_replace(['×', 'x', '″', '”', '“', '"', '\''], ['x', 'x', '"', '"', '"', '"', '"'], $value);

        return preg_replace('/\s+/u', '', $value) ?? '';
    }

    /** The last price paid for this size, else its own cost, else the product's. */
    private function lastPurchasePriceFor(Product $product, ?ProductVariant $variant): float
    {
        if ($variant) {
            $lastPaid = PurchaseOrderItem::query()
                ->where('product_variant_id', $variant->id)
                ->latest('id')
                ->value('unit_price');

            if ($lastPaid !== null && (float) $lastPaid > 0) {
                return round((float) $lastPaid, 5);
            }

            if ((float) $variant->cost_price > 0) {
                return round((float) $variant->cost_price, 5);
            }
        }

        return $this->lastPurchasePrice((int) $product->id, $product);
    }

    /**
     * A running count of what each warehouse can still give this order.
     *
     * Seeded from real availability and drawn down as the plan takes units, so
     * one shelf cannot be promised to two lines. Called with a delta it adjusts
     * the running figure; called without one it reads it.
     *
     * @return callable(int,int,int=):int
     */
    private function availabilityLedger(SalesOrder $order): callable
    {
        $ledger = [];

        $free = function (int $warehouseId, int $productId, int $delta = 0) use (&$ledger, $order): int {
            if (! isset($ledger[$warehouseId][$productId])) {
                $ledger[$warehouseId][$productId] = $this->sellableFor($productId, $warehouseId, $order);
            }

            if ($delta !== 0) {
                $ledger[$warehouseId][$productId] = max(0, $ledger[$warehouseId][$productId] + $delta);
            }

            return $ledger[$warehouseId][$productId];
        };

        // Lines that are already routed have first claim on the stock they name,
        // even though nothing is held yet — planning the rest against the full
        // shelf would promise the same units twice.
        foreach ($order->items as $item) {
            foreach ($item->allocations as $allocation) {
                $free((int) $allocation->warehouse_id, (int) $item->product_id, -1 * $item->baseQuantity((int) $allocation->quantity));
            }
        }

        return $free;
    }

    /**
     * How many units each warehouse ends up supplying.
     *
     * @return array<int,int> warehouse id => units, largest first
     */
    private function plannedSources(SalesOrder $order, ?int $fallbackWarehouseId = null): array
    {
        $fallback = $fallbackWarehouseId ?? (int) $order->fulfillment_warehouse_id;

        $sources = [];
        foreach ($order->items as $item) {
            foreach ($this->shipmentSourcesFor($item, $fallback) as $warehouseId => $quantity) {
                $sources[(int) $warehouseId] = ($sources[(int) $warehouseId] ?? 0) + (int) $quantity;
            }
        }

        arsort($sources);

        return $sources;
    }

    /**
     * The routing decision, with the order's warehouse settled.
     *
     * An order still needs one warehouse on the order itself — screens, the
     * field app's branch scope and the picking fallback all read it. An order
     * that already has one keeps it, even when the goods come from somewhere
     * else entirely: it says who is serving the customer, not where the stock
     * sits, and a branch selling the main warehouse's stock is still the
     * branch's order. Only an unrouted order takes a warehouse from here, and
     * then it is whichever building is doing most of the work.
     *
     * @param  array<int,int>  $sources
     * @return array{warehouse_id:int,split:bool,sources:array<int,int>}
     */
    private function routingResult(SalesOrder $order, array $sources): array
    {
        $warehouseId = (int) $order->fulfillment_warehouse_id
            ?: (int) (array_key_first($sources) ?? 0);

        if (! $warehouseId) {
            throw new RuntimeException('لا يوجد مستودع نشط يمكن توجيه الطلب إليه.');
        }

        $order->fulfillment_warehouse_id = $warehouseId;

        return [
            'warehouse_id' => $warehouseId,
            'split' => count($sources) > 1,
            'sources' => $sources,
        ];
    }

    /**
     * The order's routing turned inside out: what each warehouse must pick.
     *
     * `shipmentSourcesFor` answers per line ("this line comes from here and
     * there"); a picking list is per building ("fetch these lines off your
     * shelves"), so the same plan is needed the other way round.
     *
     * @return array<int,array<int,int>> warehouse id => [order item id => quantity]
     */
    private function pickingPlanFor(SalesOrder $order, int $fallbackWarehouseId): array
    {
        $order->loadMissing('items.allocations');

        $plan = [];

        foreach ($order->items as $item) {
            // In the sold unit: the picker fetches two boxes, not 24 pieces.
            foreach ($this->lineSourcesFor($item, $fallbackWarehouseId) as $warehouseId => $quantity) {
                if ($quantity <= 0) {
                    continue;
                }

                $plan[(int) $warehouseId][$item->id] =
                    ($plan[(int) $warehouseId][$item->id] ?? 0) + (int) $quantity;
            }
        }

        return $plan;
    }

    /**
     * Which warehouses a line ships from, and how much comes out of each.
     *
     * Returns `[warehouse_id => base units]`. Three shapes come out of this, and
     * they are the three ways an order gets filled:
     *
     *   - no plan            the whole line leaves the order's warehouse
     *   - a single-row plan  the whole line leaves that one warehouse
     *   - a multi-row plan   the line is split across its sources
     *
     * A plan that does not add up to the line's quantity has the remainder
     * taken from the order's own warehouse, so a stale or partial plan can
     * never ship fewer goods than the customer is being charged for.
     *
     * @return array<int,int>
     */
    /**
     * The stock-movement key for one order line at one source warehouse.
     *
     * Per product and warehouse, as it always was, so orders already shipped
     * keep the keys they were written with. A variant line adds its variant:
     * the 4" and 5" of one drain on the same order are two issues, and a
     * shared key would make the second look like a repeat and be skipped.
     */
    private function lineMovementKey(string $prefix, SalesOrder $order, $item, int $warehouseId): string
    {
        $key = $prefix.'-'.$order->id.'-'.$item->product_id.'-W'.$warehouseId;

        return $item->product_variant_id ? $key.'-V'.$item->product_variant_id : $key;
    }

    /**
     * Writes what the shipped goods cost onto the lines that ordered them.
     *
     * The cost comes out of the FIFO layers the issue consumed, so it is what
     * these units really cost rather than what the catalogue says the product
     * costs today — and recording it fixes the figure, so re-pricing the
     * product later cannot rewrite the margin of an order already shipped.
     *
     * Movements are keyed by product and source warehouse, not by line, so two
     * lines of the same product on one order share a key. Each takes the share
     * of that key's cost matching the quantity it drew from that source.
     *
     * @param  array<int,array<int,int>>  $sourcesByItem  item id => [warehouse id => base units]
     * @param  array<string,array{quantity:int, cost:float}>  $costByKey
     */
    private function recordLineCosts(SalesOrder $order, array $sourcesByItem, array $costByKey, string $movementPrefix = 'SO'): void
    {
        if ($costByKey === []) {
            return;
        }

        foreach ($order->items as $item) {
            $sources = $sourcesByItem[$item->id] ?? [];
            $cost = 0.0;
            $shipped = 0;

            foreach ($sources as $sourceWarehouseId => $quantity) {
                $issued = $costByKey[$this->lineMovementKey($movementPrefix, $order, $item, (int) $sourceWarehouseId)] ?? null;

                if ($issued === null) {
                    continue;
                }

                // What that key moved in total, against what this line asked of
                // it. Equal in every ordinary order — they differ only where a
                // product appears on two lines of the same order.
                $issuedQuantity = (int) ($issued['quantity'] ?: $quantity);
                $share = $issuedQuantity > 0 ? min(1, $quantity / $issuedQuantity) : 1;

                $cost += (float) $issued['cost'] * $share;
                $shipped += (int) $quantity;
            }

            if ($shipped <= 0) {
                continue;
            }

            $cost = round($cost, 5);

            $item->forceFill([
                'total_cost' => $cost,
                // Per unit sold, like unit_price — `shipped` counts base units.
                'unit_cost' => round($cost / $shipped * $item->stockFactor(), 5),
            ])->save();
        }

        $this->syncInvoiceLineCosts($order);
    }

    /**
     * Carries the order lines' measured cost onto the order's invoice.
     *
     * The invoice is written at confirmation, before anything ships, so its
     * lines start uncosted; the cost only becomes known when the goods issue
     * consumes layers and recordLineCosts() stamps it on the order line. Without
     * this copy, every invoice raised from an order stayed uncosted forever and
     * profit reports fell back to today's catalogue cost for it.
     *
     * Lines are paired one for one (writeInvoiceLines() creates them in order
     * line order) on product, variant and unit, so a product on two lines still
     * pairs with the right one.
     */
    public function syncInvoiceLineCosts(SalesOrder $order): int
    {
        $invoice = $this->existingInvoice($order);
        if (! $invoice) {
            return 0;
        }

        $orderLines = $order->items()->whereNotNull('unit_cost')->orderBy('id')->get();
        if ($orderLines->isEmpty()) {
            return 0;
        }

        $updated = 0;
        $used = [];

        foreach ($invoice->items()->orderBy('id')->get() as $line) {
            $match = $orderLines->first(fn ($o) => ! isset($used[$o->id])
                && (int) $o->product_id === (int) $line->product_id
                && (int) $o->product_variant_id === (int) $line->product_variant_id
                && (int) $o->product_unit_id === (int) $line->product_unit_id);

            if (! $match) {
                continue;
            }

            $used[$match->id] = true;
            $unitCost = (float) $match->unit_cost;

            $line->forceFill([
                'unit_cost' => round($unitCost, 5),
                'total_cost' => round($unitCost * (float) $line->quantity, 5),
            ])->save();
            $updated++;
        }

        return $updated;
    }

    private function shipmentSourcesFor($item, int $fallbackWarehouseId): array
    {
        // The plan is written in the unit the line was sold in; the shelves
        // count base units, so a line of two boxes of twelve moves twenty-four.
        $factor = $item->stockFactor();

        return array_map(
            fn (int $quantity) => $quantity * $factor,
            $this->lineSourcesFor($item, $fallbackWarehouseId)
        );
    }

    /**
     * shipmentSourcesFor() in the line's own unit — what the picker fetches
     * and the sourcing screen edits.
     *
     * @return array<int,int>
     */
    private function lineSourcesFor($item, int $fallbackWarehouseId): array
    {
        $allocations = $item->allocations ?? collect();

        if ($allocations->isEmpty()) {
            return [$fallbackWarehouseId => (int) $item->quantity];
        }

        $sources = [];
        foreach ($allocations as $allocation) {
            $quantity = (int) $allocation->quantity;
            if ($quantity <= 0) {
                continue;
            }

            $id = (int) $allocation->warehouse_id;
            $sources[$id] = ($sources[$id] ?? 0) + $quantity;
        }

        $planned = array_sum($sources);
        $shortfall = (int) $item->quantity - $planned;

        if ($shortfall > 0) {
            $sources[$fallbackWarehouseId] = ($sources[$fallbackWarehouseId] ?? 0) + $shortfall;
        }

        return $sources;
    }

    /**
     * Delivery — the goods reached the customer, and typically the money comes
     * back the other way.
     *
     * Settlement is offered here rather than assumed: a driver collecting cash
     * at the door and a credit customer paying next month are both ordinary,
     * and booking a payment that was never handed over would be worse than
     * leaving the invoice open. So the caller says whether money changed hands,
     * and how much.
     *
     * The collection itself goes through PaymentRecorder — the same path the
     * payments screen uses — so the invoice, the customer balance and the ledger
     * move together no matter which door the cash came through.
     */
    private function applyDelivery(SalesOrder $order, array $options): array
    {
        $order->delivered_at = now();
        $order->actual_delivery_date = now();

        $effects = ['delivered_at' => $order->delivered_at->toDateTimeString()];

        if (empty($options['settle'])) {
            return $effects;
        }

        $invoice = $this->existingInvoice($order);
        if (! $invoice) {
            throw new RuntimeException('لا توجد فاتورة لتسويتها على هذا الطلب.');
        }

        // A rep collects from their own customers only, as on the payments
        // screen. Refusing here rolls the whole delivery back, so it can be
        // recorded again without the collection.
        $user = auth()->user();
        $customerIds = array_filter(array_unique([(int) $order->customer_id, (int) $invoice->customer_id]));
        foreach ($customerIds as $customerId) {
            if ($user && ! $user->servesCustomer($customerId)) {
                throw new RuntimeException('هذا العميل غير مسند إليك. يمكنك تسجيل التسليم بدون تحصيل، والتحصيل لعملائك فقط.');
            }
        }

        $outstanding = $this->payments->outstanding($invoice);
        if ($outstanding <= 0.009) {
            $effects['settlement'] = ['already_settled' => true];

            return $effects;
        }

        // Defaults to clearing the invoice, which is what "collected on
        // delivery" almost always means; a partial amount is honoured as given.
        $amount = isset($options['settlement_amount'])
            ? round((float) $options['settlement_amount'], 5)
            : $outstanding;

        $payment = $this->payments->record($invoice, $amount, [
            'method' => $options['payment_method'] ?? null,
            'reference' => $options['payment_reference'] ?? null,
            'notes' => 'تحصيل عند تسليم الطلب '.$order->order_number,
            'sales_order_id' => $order->id,
        ]);

        $effects['settlement'] = [
            'payment_number' => $payment->payment_number,
            'amount' => (float) $payment->amount,
            'method' => $payment->payment_method,
            'remaining' => $this->payments->outstanding($invoice->refresh()),
        ];

        return $effects;
    }

    /**
     * Cancellation unwinds whatever the order had already done, without
     * rewriting history: the ledger gets reversing entries, not deletions.
     */
    private function applyCancellation(SalesOrder $order, string $from): array
    {
        $effects = [];
        $warehouseId = (int) $order->fulfillment_warehouse_id;

        if (in_array($from, self::SHIPPED_STAGES, true)) {
            // The goods are already out. Bring them back to the shelves they
            // actually left, and reverse the cost.
            //
            // Returning everything to the order's own warehouse — which is what
            // this did — put a split order's whole quantity in one building: the
            // fulfilment warehouse gained units it never shipped and the other
            // lost them for good. The ledger reversal credits each holding
            // correctly, so the books and the shelves stopped agreeing.
            $order->loadMissing('items.allocations');

            $returned = [];

            foreach ($order->items as $item) {
                foreach ($this->shipmentSourcesFor($item, $warehouseId) as $sourceId => $quantity) {
                    if ($quantity <= 0) {
                        continue;
                    }

                    $this->inventory->receive(
                        (int) $item->product_id,
                        (int) $quantity,
                        (int) $sourceId,
                        [
                            // Keyed per source as well as per product, matching
                            // the shipment: one return per warehouse, and a
                            // shared key would make the second look like a
                            // repeat of the first and be skipped.
                            'key' => $this->lineMovementKey('SO-CANCEL', $order, $item, (int) $sourceId),
                            'reference' => 'sales_order_cancelled',
                            'source' => $order->id,
                            'reason' => 'إرجاع مخزون لإلغاء طلب بيع رقم '.$order->order_number,
                            'unit_cost' => (float) ($item->product?->cost_price ?? 0),
                            'cost_variant_id' => $item->product_variant_id,
                        ]
                    );

                    $returned[(int) $sourceId] = ($returned[(int) $sourceId] ?? 0) + (int) $quantity;
                    ProductVariant::adjustStockCount($item->product_variant_id, (int) $quantity);
                }
            }

            $this->reverseLive('so_cogs:'.$order->id);
            $effects['stock_returned'] = true;
            $effects['returned_by_warehouse'] = $returned;
        } elseif (in_array($from, self::RESERVED_STAGES, true)) {
            // Still on the shelf, just held for this order — let it go.
            $this->releaseAll($order, $warehouseId);
            $effects['reservation_released'] = true;
        }

        // A pending picking list would send someone to the shelf for a sale
        // that is off.
        if ($cancelledList = $this->picking->cancelForOrder($order)) {
            $effects['picking_list_cancelled'] = $cancelledList->list_number;
        }

        // The receivable was raised when the invoice was, so the live invoice —
        // not a timestamp — is what says whether there is anything to reverse.
        $invoice = $this->existingInvoice($order);
        if ($invoice) {
            $this->reverseLive('invoice:'.$invoice->id);
            $invoice->update(['status' => Invoice::STATUS_CANCELLED, 'paid_at' => null]);
            $effects['invoice_cancelled'] = $invoice->invoice_number;

            $order->customer?->updateBalance(-1 * (float) $invoice->total);
            $effects['customer_balance_reversed'] = round((float) $invoice->total, 5);
        }

        return $effects;
    }

    /* ------------------------------------------------------------------ *
     * Amending a confirmed order
     * ------------------------------------------------------------------ */

    /**
     * Rewrites the lines of an order that is past confirmation but not yet
     * delivered, and moves everything that stands behind them: the stock hold
     * (or, once shipped, the stock itself and its cost), the picking lists,
     * and the invoice with its entry and the customer's balance.
     *
     * The old lines are undone the way a cancellation would undo them and the
     * new ones applied the way their stage would apply them, so an amended
     * order ends up exactly where it would be had it been raised that way.
     * The caller has already written the order's new totals.
     *
     * @param  list<array<string,mixed>>  $lineItems  rows for sales_order_items
     */
    public function amendLines(SalesOrder $order, array $lineItems): array
    {
        $status = $order->status;
        if (! in_array($status, self::AMENDABLE_STAGES, true)) {
            throw new RuntimeException('لا يمكن تعديل بنود طلب في مرحلة "'.$this->statusLabel($status).'".');
        }
        if ($lineItems === []) {
            throw new RuntimeException('لا يمكن أن تخلو الطلبية من البنود. ألغِ الطلب بدلاً من ذلك.');
        }

        $invoice = $this->existingInvoice($order);
        if ($invoice) {
            if ($invoice->creditNotes()->where('status', '!=', 'cancelled')->exists()
                || RmaRequest::where('invoice_id', $invoice->id)->whereNotIn('status', [RmaRequest::STATUS_CANCELLED, RmaRequest::STATUS_REJECTED])->exists()) {
                throw new RuntimeException('على فاتورة هذا الطلب مرتجع أو إشعار دائن، فلا يمكن تعديل بنوده.');
            }
            if ((float) $order->total < (float) $invoice->paid_amount - 0.009) {
                throw new RuntimeException('إجمالي الطلبية بعد التعديل أقل مما دفعه العميل على فاتورتها.');
            }
        }

        // A delivered order is undone and re-issued the way a shipped one is:
        // either way the goods have left the shelf.
        $shipped = in_array($status, self::SHIPPED_STAGES, true);
        $warehouseId = (int) $order->fulfillment_warehouse_id;
        // Keeps this amendment's movements and entry apart from the shipment's
        // and from any earlier amendment's.
        $tag = now()->format('YmdHisu');
        $effects = ['amended' => true];

        $order->load('items.product', 'items.allocations');

        // Undo the old lines.
        if ($shipped) {
            foreach ($order->items as $item) {
                foreach ($this->shipmentSourcesFor($item, $warehouseId) as $sourceId => $quantity) {
                    if ($quantity <= 0) {
                        continue;
                    }

                    $this->inventory->receive((int) $item->product_id, (int) $quantity, (int) $sourceId, [
                        'key' => $this->lineMovementKey('SO-AMEND-'.$tag, $order, $item, (int) $sourceId),
                        'reference' => 'sales_order_amended',
                        'source' => $order->id,
                        'reason' => 'إرجاع مخزون لتعديل بنود طلب بيع رقم '.$order->order_number,
                        'unit_cost' => (float) ($item->product?->cost_price ?? 0),
                        'cost_variant_id' => $item->product_variant_id,
                    ]);
                    ProductVariant::adjustStockCount($item->product_variant_id, (int) $quantity);
                }
            }
            $this->reverseLive('so_cogs:'.$order->id);
        } else {
            $this->releaseAll($order, $warehouseId);
            // The old instruction no longer matches the order; a fresh one is
            // raised below. A finished list is stood down too, or the new
            // lines would be shipped against the old count.
            PickingList::where('sales_order_id', $order->id)
                ->where('status', '!=', PickingList::STATUS_CANCELLED)
                ->get()
                ->each->cancel();
        }

        // Replace the lines. Picking records keep the product they name but
        // let go of the line, which is about to be removed.
        $oldIds = $order->items->pluck('id');
        PickingListItem::whereIn('sales_order_item_id', $oldIds)->update(['sales_order_item_id' => null]);
        $order->items()->delete();
        foreach ($lineItems as $row) {
            $order->items()->create($row);
        }
        $order->unsetRelation('items');
        $order->load('items.product', 'items.allocations');

        // Apply the new lines at the order's stage.
        $routing = $this->planSourcing($order);
        $warehouseId = (int) $routing['warehouse_id'];
        $order->fulfillment_warehouse_id = $warehouseId;
        $this->assertCanCover($order, $warehouseId);

        if ($shipped) {
            $issued = $this->issueOrderGoods(
                $order,
                $warehouseId,
                'so_cogs:'.$order->id.':amended:'.$tag,
                consumeReserved: false,
                movementPrefix: 'SO-AMEND-ISSUE-'.$tag,
            );
            $effects['stock_movements'] = $issued['movements'];
            $effects['cost_of_goods_sold'] = round($issued['cost'], 5);
        } else {
            $this->reserveAll($order, $warehouseId);
            try {
                $lists = $this->picking->createPickingListsForPlan($order, $this->pickingPlanFor($order, $warehouseId));
                $effects['picking_lists'] = collect($lists)->map(fn ($list) => $list->list_number)->values()->all();
            } catch (\Throwable $e) {
                $effects['picking_list_error'] = $e->getMessage();
                report($e);
            }
        }
        $effects['routing'] = $routing;

        if ($invoice) {
            $invoice->items()->delete();
            $this->writeInvoiceLines($invoice, $order);
            $effects['customer_balance_change'] = $this->restateInvoice($order, $invoice, 'بعد تعديل بنود الطلب');
            $effects['invoice_number'] = $invoice->invoice_number;
        }

        $order->save();
        $this->recordHistory($order, $status, $status, 'تعديل بنود الطلب', $effects);

        return $effects;
    }

    /**
     * Reverses every live entry posted under a key — the original and any
     * restatement or amendment filed beneath it (`key:…`).
     */
    private function reverseLive(string $key): void
    {
        JournalEntryHeader::where(fn ($q) => $q->where('posting_key', $key)->orWhere('posting_key', 'like', $key.':%'))
            ->whereNull('reversal_of_id')
            ->where('status', '!=', 'reversed')
            ->orderBy('id')
            ->get()
            ->each(fn (JournalEntryHeader $entry) => $this->ledger->reverseEntry($entry));
    }

    /* ------------------------------------------------------------------ *
     * Fulfilment type
     * ------------------------------------------------------------------ */

    /**
     * Changes how an order will be fulfilled, and moves everything that follows
     * from that: which warehouse serves it, what the customer is charged for
     * delivery, and the invoice and ledger behind that charge.
     *
     * Refused once the goods have shipped — at that point the delivery method is
     * a fact, not a plan, and re-routing would describe a shipment that did not
     * happen.
     */
    public function changeFulfillmentType(SalesOrder $order, string $type, array $options = []): array
    {
        $allowedTypes = [SalesOrder::FULFILLMENT_SHIP, SalesOrder::FULFILLMENT_PICKUP, SalesOrder::FULFILLMENT_DELIVERY];

        if (! in_array($type, $allowedTypes, true)) {
            throw new RuntimeException('نوع تنفيذ غير معروف: '.$type);
        }

        return DB::transaction(function () use ($order, $type, $options) {
            $order = SalesOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $order->load('items.product');

            if (in_array((string) $order->status, self::SHIPPED_STAGES, true)) {
                throw new RuntimeException(
                    'لا يمكن تغيير نوع التنفيذ بعد شحن الطلب — البضاعة غادرت المستودع فعلاً.'
                );
            }

            if ($order->status === SalesOrder::STATUS_CANCELLED) {
                throw new RuntimeException('لا يمكن تغيير نوع التنفيذ لطلب ملغي.');
            }

            $previousType = $order->fulfillment_type;
            $previousWarehouseId = (int) $order->fulfillment_warehouse_id;

            // An order already drawn from two buildings cannot become a
            // collection: the customer would have to call at both counters. The
            // sourcing screen is where that is undone, and saying so is more use
            // than switching the type and leaving the split behind it.
            if ($type === SalesOrder::FULFILLMENT_PICKUP) {
                $order->loadMissing('items.allocations');
                $sources = $this->plannedSources($order);

                if (count($sources) > 1) {
                    throw new RuntimeException(
                        'الطلب مقسّم على '.count($sources).' مستودعات، ولا يمكن استلامه من الفرع من عدة أماكن. '
                        .'وحّد مصدر البضاعة من شاشة "مصدر البضاعة" أولاً.'
                    );
                }
            }

            $order->fulfillment_type = $type;

            // Re-route. An explicit warehouse from the operator wins over the
            // recommendation — they may know something the stock figures do not.
            $targetWarehouseId = (int) ($options['fulfillment_warehouse_id'] ?? 0)
                ?: (int) $this->pickWarehouse($order, $type);

            if (! $targetWarehouseId) {
                throw new RuntimeException('لا يوجد مستودع نشط يمكن توجيه الطلب إليه.');
            }

            $effects = ['from_type' => $previousType, 'to_type' => $type];

            // A confirmed order is holding stock somewhere. Moving it means
            // moving the hold too, and only after checking the new location can
            // honour it — releasing first would risk losing the units to
            // another order if the new warehouse turns out to be short.
            if ($this->holdsReservation($order) && $targetWarehouseId !== $previousWarehouseId) {
                $this->assertCanCover($order, $targetWarehouseId);
                $this->reserveAll($order, $targetWarehouseId);
                $this->releaseAll($order, $previousWarehouseId);
                $effects['reservation_moved'] = [
                    'from_warehouse_id' => $previousWarehouseId,
                    'to_warehouse_id' => $targetWarehouseId,
                ];
            }

            $order->fulfillment_warehouse_id = $targetWarehouseId;
            $effects['warehouse_id'] = $targetWarehouseId;

            // Collecting in person costs the customer no delivery fee. Going the
            // other way, the operator supplies the fee — the system has no rate
            // card to invent one from.
            $newShipping = $type === SalesOrder::FULFILLMENT_PICKUP
                ? 0.0
                : round((float) ($options['shipping_cost'] ?? $order->shipping_cost ?? 0), 5);

            if (round((float) $order->shipping_cost, 5) !== $newShipping) {
                $effects['shipping_cost'] = ['from' => round((float) $order->shipping_cost, 5), 'to' => $newShipping];
                $order->shipping_cost = $newShipping;
                $this->recalculateTotals($order);
                $effects['total'] = round((float) $order->total, 5);
            }

            $order->save();

            // The invoice was raised off the old figures. Rather than editing a
            // posted document, the old entry is reversed and the corrected
            // invoice re-posted, so the audit trail shows both.
            if (isset($effects['shipping_cost']) && $invoice = $this->existingInvoice($order)) {
                $balanceDelta = $this->restateInvoice($order, $invoice);
                $effects['invoice_restated'] = $invoice->invoice_number;
                $effects['customer_balance_delta'] = $balanceDelta;
            }

            return $effects;
        });
    }

    /* ------------------------------------------------------------------ *
     * Invoicing
     * ------------------------------------------------------------------ */

    /**
     * The order's invoice, creating it if this is the first time. One live
     * invoice per order: the old code had two independent creation paths and
     * neither checked, so an order could carry several.
     */
    public function ensureInvoice(SalesOrder $order): Invoice
    {
        $existing = $this->existingInvoice($order);
        if ($existing) {
            return $existing;
        }

        $order->loadMissing('items.product', 'customer');

        // The customer's limit applies when the order becomes an invoice.
        if ($refusal = app(CreditLimitGuard::class)->check(
            $order->customer_id ? (int) $order->customer_id : null,
            round((float) $order->total - (float) ($order->paid_amount ?? 0), 5),
            auth()->user(),
            false,
            $order->order_number ?? null
        )) {
            throw new RuntimeException($refusal);
        }

        $invoice = Invoice::create([
            'invoice_number' => $this->nextInvoiceNumber(),
            'customer_id' => $order->customer_id,
            'sales_order_id' => $order->id,
            // The sale is credited to the rep the order was raised for.
            'assigned_employee_id' => $order->assigned_employee_id,
            'warehouse_id' => $order->fulfillment_warehouse_id,
            'subtotal' => $order->subtotal,
            'tax' => $order->tax,
            'tax_percent' => $order->tax_percent,
            'discount' => $order->discount,
            'discount_percent' => $order->discount_percent,
            'additional_charges' => $order->shipping_cost ?? 0,
            'total' => $order->total,
            'paid_amount' => 0,
            'due_amount' => $order->total,
            'status' => Invoice::STATUS_CONFIRMED,
            'notes' => $order->notes,
            'created_by' => auth()->id(),
            'currency' => $order->currency ?: base_currency_code(),
        ]);

        $this->writeInvoiceLines($invoice, $order);

        // Link any expenses recorded on this sales order to the generated invoice
        Expense::where('sales_order_id', $order->id)
            ->whereNull('invoice_id')
            ->update(['invoice_id' => $invoice->id]);

        return $invoice;
    }

    /** Writes the invoice's lines from the order's, one for one. */
    private function writeInvoiceLines(Invoice $invoice, SalesOrder $order): void
    {
        foreach ($order->items as $item) {
            $warehouseId = $item->allocations()->orderByDesc('quantity')->value('warehouse_id')
                ?? $order->fulfillment_warehouse_id;

            // `invoice_items` stores `product_name` (NOT NULL), `tax_amount` and
            // `total_price`. The previous code wrote `description`, `tax` and
            // `total` — none of which are columns on this table — so the insert
            // failed on the missing product_name and took the whole confirmation
            // down with it. That is why no order had ever reached the ledger.
            $line = $invoice->items()->create([
                'warehouse_id' => $warehouseId,
                'product_id' => $item->product_id,
                'product_variant_id' => $item->product_variant_id,
                // A variant line is named for its variant ("floor drain - 4\""),
                // which the order line already carries.
                // A line without a variant whose description is the product's
                // name plus a size ("elbow - 32 mm") keeps that size too.
                'product_name' => ($item->product_variant_id || ($item->product && $this->sizeSuffixOf($item->product, $item->description) !== null) ? $item->description : null)
                    ?? $item->product->name_ar ?? $item->product->name_en ?? $item->product->name ?? ('#'.$item->product_id),
                'quantity' => $item->quantity,
                'unit_price' => $item->unit_price,
                'discount' => $item->discount ?? 0,
                'tax_amount' => $item->tax ?? 0,
                // The invoice sells in the unit the order did; without these
                // a line of 2 kg would read, and return, as 2 grams.
                'product_unit_id' => $item->product_unit_id,
                'unit_name' => $item->unit_name,
                'unit_multiplier' => $item->unit_multiplier ?? 1,
            ]);

            // Already shipped (invoice raised late): the cost is known, carry
            // it. Cost is outside $fillable on purpose, hence forceFill.
            if ($item->unit_cost !== null) {
                $line->forceFill([
                    'unit_cost' => round((float) $item->unit_cost, 5),
                    'total_cost' => round((float) $item->unit_cost * (float) $item->quantity, 5),
                ])->save();
            }
        }
    }

    /** The order's live invoice, if it has one. A cancelled one does not count. */
    public function existingInvoice(SalesOrder $order): ?Invoice
    {
        return Invoice::where('sales_order_id', $order->id)
            ->where('status', '!=', Invoice::STATUS_CANCELLED)
            ->latest('id')
            ->first();
    }

    /**
     * Rewrites an invoice to match the order it came from and re-posts it.
     *
     * @return float how much the customer's balance moved
     */
    private function restateInvoice(SalesOrder $order, Invoice $invoice, string $reason = 'بعد تغيير نوع التنفيذ'): float
    {
        $previousTotal = (float) $invoice->total;

        // The original entry and any earlier restatement: reversing only the
        // original left a previous restatement live beside the new one.
        $this->reverseLive('invoice:'.$invoice->id);

        $invoice->update([
            'subtotal' => $order->subtotal,
            'tax' => $order->tax,
            'tax_percent' => $order->tax_percent,
            'discount' => $order->discount,
            'discount_percent' => $order->discount_percent,
            'additional_charges' => $order->shipping_cost ?? 0,
            'total' => $order->total,
            'due_amount' => max(0, (float) $order->total - (float) $invoice->paid_amount),
        ]);

        // `post()` short-circuits on a posting key it has already seen, and the
        // original key is now attached to a reversed entry — so the restatement
        // needs a key of its own.
        $this->ledger->post(
            // Unique per restatement: two in the same second shared a key, and
            // post() returned the first instead of writing the second.
            key: 'invoice:'.$invoice->id.':restated:'.now()->format('YmdHisu'),
            date: now()->toDateString(),
            description: 'إعادة إثبات فاتورة '.$invoice->invoice_number.' '.$reason,
            lines: $this->invoiceLines($invoice),
            reference: $invoice,
            module: 'sales',
            currency: $invoice->currency,
        );

        $delta = round((float) $order->total - $previousTotal, 5);
        if (abs($delta) > 0.005) {
            $order->customer?->updateBalance($delta);
        }

        return $delta;
    }

    /** The revenue-side lines for an invoice, matching LedgerPostingService::postInvoice. */
    private function invoiceLines(Invoice $invoice): array
    {
        $total = round((float) $invoice->total, 5);
        $tax = round((float) $invoice->tax, 5);
        $charges = round((float) ($invoice->additional_charges ?? 0), 5);
        $goods = round($total - $tax - $charges, 5);

        $label = 'فاتورة '.$invoice->invoice_number;

        $lines = [['role' => 'accounts_receivable', 'debit' => $total, 'description' => 'ذمم مدينة - '.$label]];

        if ($goods > 0) {
            $lines[] = ['role' => 'sales_revenue', 'credit' => $goods, 'description' => 'إيراد مبيعات - '.$label];
        }
        if ($charges > 0) {
            $lines[] = ['role' => 'additional_charges_revenue', 'credit' => $charges, 'description' => 'إيراد شحن وخدمات - '.$label];
        }
        if ($tax > 0) {
            $lines[] = ['role' => 'tax_payable', 'credit' => $tax, 'description' => 'ضريبة مستحقة - '.$label];
        }

        return $lines;
    }

    /**
     * Invoice numbering. The old `Invoice::count() + 1` reused a number as soon
     * as any invoice was deleted, and two simultaneous requests always collided.
     * Derived from the last id instead, under a lock.
     */
    private function nextInvoiceNumber(): string
    {
        $lastId = (int) (Invoice::orderByDesc('id')->lockForUpdate()->value('id') ?? 0);

        return DocumentNumbers::lead('invoice').now()->format('Ymd').'-'.str_pad((string) ($lastId + 1), 5, '0', STR_PAD_LEFT);
    }

    private function syncInvoiceStatus(SalesOrder $order, string $status): void
    {
        $invoice = $this->existingInvoice($order);

        // Never downgrade an invoice that a payment has already settled.
        if ($invoice && $invoice->status !== Invoice::STATUS_DELIVERED) {
            $invoice->update(['status' => $status]);
        }
    }

    /* ------------------------------------------------------------------ *
     * Stock helpers
     * ------------------------------------------------------------------ */

    private function reserveAll(SalesOrder $order, int $warehouseId): void
    {
        $order->loadMissing('items.allocations');

        foreach ($order->items as $item) {
            // Held where the goods will actually be taken from. Reserving the
            // whole line at one warehouse while shipping it from two left the
            // first over-held and the second unprotected, so a split line's
            // second half could be sold out from under it before it shipped.
            foreach ($this->shipmentSourcesFor($item, $warehouseId) as $sourceId => $quantity) {
                $ok = $this->inventory->reserve((int) $item->product_id, (int) $quantity, (int) $sourceId);

                if (! $ok) {
                    throw new RuntimeException(sprintf(
                        'تعذّر حجز %d من "%s" في مستودع %s — الكمية المتاحة تغيّرت.',
                        $quantity,
                        $item->product->name_ar ?? $item->product->name ?? ('#'.$item->product_id),
                        Warehouse::find($sourceId)?->name ?? ('#'.$sourceId)
                    ));
                }
            }
        }
    }

    private function releaseAll(SalesOrder $order, ?int $warehouseId): void
    {
        if (! $warehouseId) {
            return;
        }

        $order->loadMissing('items.allocations');

        // Released from wherever it was held. Releasing the whole line from one
        // warehouse would leave a split line's other source held for an order
        // that no longer exists.
        foreach ($order->items as $item) {
            foreach ($this->shipmentSourcesFor($item, $warehouseId) as $sourceId => $quantity) {
                $this->inventory->release((int) $item->product_id, (int) $quantity, (int) $sourceId);
            }
        }
    }

    /**
     * Refuses the move unless every line can be served from the place it is
     * planned to come from, naming the products that fall short rather than
     * failing on the first one.
     *
     * Checked per source, not against the order's own warehouse. A line topped
     * up from the main warehouse — the field app's shortage flow — is held and
     * shipped from there, so measuring it against the branch reported a
     * shortfall that did not exist and made such an order impossible to confirm.
     * This mirrors reserveAll(), which was already source-aware; the check and
     * the act it guards now ask the same question.
     */
    private function assertCanCover(SalesOrder $order, int $warehouseId): void
    {
        $order->loadMissing('items.allocations');

        $short = [];

        foreach ($order->items as $item) {
            foreach ($this->shipmentSourcesFor($item, $warehouseId) as $sourceId => $required) {
                $available = $this->sellableFor((int) $item->product_id, (int) $sourceId, $order);

                if ($available < $required) {
                    $short[] = sprintf(
                        '%s في مستودع "%s" (مطلوب %d، متاح %d)',
                        $item->product->name_ar ?? $item->product->name ?? ('#'.$item->product_id),
                        Warehouse::find($sourceId)?->name ?? ('#'.$sourceId),
                        $required,
                        $available
                    );
                }
            }
        }

        if ($short) {
            throw new RuntimeException('الرصيد غير كافٍ: '.implode('، ', $short).'.');
        }
    }

    /**
     * Units of a product this order could take from a warehouse.
     *
     * An order that already holds a reservation must not be told it is short by
     * its own hold — that would make re-routing or re-checking a confirmed order
     * impossible — so its own reserved units are counted back in.
     *
     * Summed across every inventory row in the warehouse (warehouse-level and
     * per-bin). Measuring only first() understated coverage whenever stock sat
     * on a bin row while an empty warehouse-level row existed beside it.
     */
    private function sellableFor(int $productId, int $warehouseId, SalesOrder $order): int
    {
        $rows = WarehouseInventory::where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->get();

        if ($rows->isEmpty()) {
            return 0;
        }

        $sellable = (int) $rows->sum(
            fn ($row) => max(0, (int) $row->available_quantity - (int) $row->reserved_quantity)
        );

        $ownHold = $this->ownHoldAt($order, $productId, $warehouseId);
        if ($ownHold > 0) {
            $totalReserved = (int) $rows->sum(fn ($row) => (int) $row->reserved_quantity);
            $sellable += min($ownHold, $totalReserved);
        }

        return $sellable;
    }

    /**
     * How much of a product this order is itself holding at one warehouse.
     *
     * Read from the sourcing plan rather than assumed to sit at the order's
     * fulfilment warehouse. A split order holds units in two places, and
     * crediting the whole line back at one of them told the caller a warehouse
     * had stock it does not — enough to pass a coverage check that the
     * reservation would then refuse.
     */
    private function ownHoldAt(SalesOrder $order, int $productId, int $warehouseId): int
    {
        if (! $this->holdsReservation($order)) {
            return 0;
        }

        $fallback = (int) $order->fulfillment_warehouse_id;
        $held = 0;

        foreach ($order->items as $item) {
            if ((int) $item->product_id !== $productId) {
                continue;
            }

            $held += (int) ($this->shipmentSourcesFor($item, $fallback)[$warehouseId] ?? 0);
        }

        return $held;
    }

    /* ------------------------------------------------------------------ */

    /**
     * Whether the order is currently holding stock.
     *
     * Keyed on the status, not on `confirmed_at`. Orders confirmed by the old
     * code never got that timestamp, so trusting it let a legacy order skip the
     * availability check entirely and re-route to a warehouse holding none of
     * the goods.
     */
    private function holdsReservation(SalesOrder $order): bool
    {
        return in_array((string) $order->status, self::RESERVED_STAGES, true);
    }

    private function assertHasItems(SalesOrder $order): void
    {
        if ($order->items->isEmpty()) {
            throw new RuntimeException('لا يمكن تأكيد طلب بلا أصناف.');
        }
    }

    /**
     * Keeps the order total in step with its parts. Delivery charged to the
     * customer belongs in the total — it was previously stored on the order but
     * left out of it, so the invoice under-billed every shipped order.
     */
    private function recalculateTotals(SalesOrder $order): void
    {
        $subtotal = $order->items->sum(
            fn ($item) => ((float) $item->unit_price * (int) $item->quantity)
                - (float) ($item->discount ?? 0)
                + (float) ($item->tax ?? 0)
        );

        $order->subtotal = round($subtotal, 5);
        $order->total = round(
            $subtotal - (float) ($order->discount ?? 0) + (float) ($order->tax ?? 0) + (float) ($order->shipping_cost ?? 0),
            5
        );
    }

    private function statusLabel(string $status): string
    {
        return match ($status) {
            SalesOrder::STATUS_PENDING => 'معلق',
            SalesOrder::STATUS_CONFIRMED => 'مؤكد',
            SalesOrder::STATUS_PROCESSING => 'قيد المعالجة',
            SalesOrder::STATUS_SHIPPED => 'تم الشحن',
            SalesOrder::STATUS_DELIVERED => 'تم التسليم',
            SalesOrder::STATUS_CANCELLED => 'ملغي',
            default => $status,
        };
    }

    /* ------------------------------------------------------------------ *
     * Source selection
     * ------------------------------------------------------------------ */

    /**
     * The per-line sourcing plan, with what each warehouse could actually give.
     *
     * This is what the operator chooses from: for every line, every warehouse
     * that holds any of it, how much is free there, and how much the current
     * plan takes. Without it the split is invisible — the order simply ships
     * from wherever the plan happens to say.
     *
     * @return array<string,mixed>
     */
    public function sourcingPlan(SalesOrder $order): array
    {
        $order->loadMissing('items.product', 'items.allocations', 'routings');

        $warehouses = Warehouse::where('is_active', true)->orderByDesc('is_primary')->orderBy('id')->get();

        // Only the chosen routings are offered as sources. A warehouse already
        // carrying an allocation stays on the list even if it has since been
        // deselected, otherwise the quantity sitting there would vanish from the
        // screen while still being real — invisible, unshippable, and impossible
        // to correct from here.
        $selected = $this->selectedRoutingIds($order);
        if ($selected !== null) {
            $allocated = $order->items
                ->flatMap(fn ($item) => $item->allocations->pluck('warehouse_id'))
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->all();

            $allowed = array_unique([...$selected, ...$allocated]);
            $warehouses = $warehouses->whereIn('id', $allowed)->values();
        }

        $fallback = (int) $order->fulfillment_warehouse_id;

        $lines = $order->items->map(function ($item) use ($warehouses, $order, $fallback) {
            // The screen edits the plan in the line's own unit, so what each
            // warehouse can give is shown in whole units of it too.
            $planned = $this->lineSourcesFor($item, $fallback);

            $sources = $warehouses->map(function (Warehouse $w) use ($item, $order, $planned) {
                return [
                    'warehouse_id' => $w->id,
                    'warehouse_name' => $w->name,
                    'is_primary' => (bool) $w->is_primary,
                    'available' => intdiv($this->sellableFor((int) $item->product_id, $w->id, $order), $item->stockFactor()),
                    'allocated' => (int) ($planned[$w->id] ?? 0),
                ];
            })->values();

            $allocated = (int) array_sum($planned);

            return [
                'item_id' => $item->id,
                'product_id' => (int) $item->product_id,
                'product_name' => $item->product->name_ar ?? $item->product->name_en ?? ('#'.$item->product_id),
                // Null-safe: a line whose product was deleted still has to
                // render, and this raised "property sku on null" on every load
                // of an order carrying one. The name above only escaped it
                // because `??` swallows the same warning.
                'sku' => $item->product?->sku,
                'quantity' => (int) $item->quantity,
                'unit_name' => $item->unit_name,
                'allocated' => $allocated,
                'remaining' => max(0, (int) $item->quantity - $allocated),
                // A plan is only complete when every unit has a source named.
                'is_complete' => $allocated === (int) $item->quantity,
                'has_explicit_plan' => $item->allocations->isNotEmpty(),
                'sources' => $sources,
            ];
        })->values();

        return [
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'fulfillment_warehouse_id' => $fallback,
            'editable' => $this->sourcingEditable($order),
            // `null` tells the screen no routing has been narrowed down yet, so
            // it can say so rather than implying every warehouse was chosen.
            'selected_warehouse_ids' => $selected,
            'lines' => $lines,
        ];
    }

    /**
     * Replaces the set of warehouses the order is routed through.
     *
     * The owning warehouse (`fulfillment_warehouse_id`) is kept inside the
     * selection: it is where an unallocated line is picked from, so a selection
     * that excluded it would describe a plan the shipment could not carry out.
     * If the current owner is dropped, the first chosen warehouse takes over.
     *
     * Removing a warehouse that still holds part of the plan is refused rather
     * than applied. Silently deleting those allocations would release stock the
     * order is holding — on a confirmed order, stock another order could then
     * take — and the operator would have no way to see what was lost.
     *
     * @param  array<int,int>  $warehouseIds
     * @return array<string,mixed>
     *
     * @throws RuntimeException
     */
    public function saveRoutings(SalesOrder $order, array $warehouseIds): array
    {
        return DB::transaction(function () use ($order, $warehouseIds) {
            $order = SalesOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $order->load('items.product', 'items.allocations', 'routings');

            if (! $this->sourcingEditable($order)) {
                throw new RuntimeException(
                    'لا يمكن تغيير توجيهات الطلب بعد شحنه — ما خرج من المستودعات واقعة لا تُعدَّل.'
                );
            }

            $ids = collect($warehouseIds)->map(fn ($id) => (int) $id)->unique()->values();

            if ($ids->isEmpty()) {
                throw new RuntimeException('اختر مستودعاً واحداً على الأقل لتوجيه الطلب إليه.');
            }

            $active = Warehouse::whereIn('id', $ids)->where('is_active', true)->pluck('id')
                ->map(fn ($id) => (int) $id);

            if ($active->count() !== $ids->count()) {
                throw new RuntimeException('بعض المستودعات المختارة غير نشطة.');
            }

            // A collection happens at one counter, so it cannot be routed
            // through several places at once.
            if ($order->fulfillment_type === SalesOrder::FULFILLMENT_PICKUP && $ids->count() > 1) {
                throw new RuntimeException(
                    'طلب الاستلام من الفرع يُوجَّه إلى فرع واحد فقط — لا يمكن للعميل الاستلام من عدة أماكن.'
                );
            }

            $this->assertNoAllocationsOutside($order, $ids->all());

            $order->routings()->sync($ids->all());

            // The owner has to be one of the chosen. Keeping it when still
            // chosen avoids moving an order out of the branch that raised it.
            if (! $ids->contains((int) $order->fulfillment_warehouse_id)) {
                $order->fulfillment_warehouse_id = $ids->first();
                $order->save();
            }

            return $this->sourcingPlan($order->refresh());
        });
    }

    /**
     * Refuses dropping a warehouse that still supplies part of the order.
     *
     * @param  array<int,int>  $keeping
     *
     * @throws RuntimeException
     */
    private function assertNoAllocationsOutside(SalesOrder $order, array $keeping): void
    {
        $stranded = [];

        foreach ($order->items as $item) {
            foreach ($item->allocations as $allocation) {
                $warehouseId = (int) $allocation->warehouse_id;
                if ((int) $allocation->quantity <= 0 || in_array($warehouseId, $keeping, true)) {
                    continue;
                }

                $name = Warehouse::find($warehouseId)?->name ?? ('#'.$warehouseId);
                $product = $item->product->name_ar ?? $item->product->name ?? ('#'.$item->product_id);
                $stranded[] = sprintf('%s (%d من "%s")', $name, (int) $allocation->quantity, $product);
            }
        }

        if ($stranded) {
            throw new RuntimeException(
                'لا يمكن إزالة توجيه ما زال يزوّد الطلب: '.implode('، ', $stranded)
                .'. صفّر الكمية من شاشة "مصدر البضاعة" أولاً.'
            );
        }
    }

    /**
     * Refuses a plan that sources from a warehouse the order was not routed to.
     *
     * Names the offenders rather than failing on the first, so an operator
     * fixing a stale plan sees the whole list in one go.
     *
     * @param  array<int,array<int,int>>  $plan  item id => [warehouse id => quantity]
     *
     * @throws RuntimeException
     */
    private function assertSourcesAreRouted(SalesOrder $order, array $plan): void
    {
        $selected = $this->selectedRoutingIds($order);
        if ($selected === null) {
            return;
        }

        $stray = [];

        foreach ($plan as $warehouses) {
            foreach ($warehouses as $warehouseId => $quantity) {
                if ((int) $quantity <= 0 || in_array((int) $warehouseId, $selected, true)) {
                    continue;
                }

                $stray[(int) $warehouseId] = Warehouse::find($warehouseId)?->name ?? ('#'.$warehouseId);
            }
        }

        if ($stray) {
            throw new RuntimeException(
                'لا يمكن السحب من مستودعات خارج توجيهات الطلب: '.implode('، ', $stray)
                .'. أضفها إلى التوجيهات أولاً أو وزّع الكمية على المستودعات المختارة.'
            );
        }
    }

    /**
     * The warehouse ids this order may draw on, or `null` when nobody has said.
     *
     * `null` and "every warehouse" are deliberately different answers. An order
     * nobody has routed can be filled from anywhere, which is what the sourcing
     * screen used to assume for every order — so a line offered a dozen
     * locations and the operator had to remember which ones were actually part
     * of the plan. Once even one routing is chosen, the choice is the plan and
     * everything else is off the table.
     *
     * @return array<int,int>|null
     */
    public function selectedRoutingIds(SalesOrder $order): ?array
    {
        $order->loadMissing('routings');

        if ($order->routings->isEmpty()) {
            return null;
        }

        $ids = $order->routings->pluck('id')->map(fn ($id) => (int) $id);

        // The owning warehouse is always part of its own order: an unallocated
        // line falls back to it at shipment, so excluding it would let the plan
        // name a source the shipment would then ignore.
        $owner = (int) $order->fulfillment_warehouse_id;
        if ($owner && ! $ids->contains($owner)) {
            $ids->push($owner);
        }

        return $ids->unique()->values()->all();
    }

    /**
     * Where each line of an order not yet saved should come from.
     *
     * The new-order wizard asks this before anything is written, so the seller
     * sees — and can change — which warehouse fills what, instead of finding
     * out at confirmation.
     *
     * Stock is counted per product, and two lines can draw on the same
     * product (two sizes of it), so availability is shared across the lines
     * rather than offered to each in full. One warehouse that can fill the
     * whole order is preferred — one pick, one shipment — with the order's own
     * warehouse first among equals, then the primary. Failing that, each line
     * is filled greedily: its preferred warehouse, then whichever holds most.
     *
     * Nothing is reserved; the result is a starting point the seller edits.
     *
     * @param  array<int, array{product_id:int, quantity:int, product_unit_id?:int}>  $items
     * @return array{preferred_warehouse_id: ?int, single_source: bool, warehouses: list<array<string,mixed>>, lines: list<array<string,mixed>>}
     */
    public function suggestSourcing(array $items, ?int $preferredWarehouseId = null): array
    {
        $warehouses = Warehouse::where('is_active', true)->orderByDesc('is_primary')->orderBy('id')->get();
        $productIds = collect($items)->pluck('product_id')->map(fn ($id) => (int) $id)->unique()->values();

        // Free stock per product per warehouse, net of what is already held.
        $free = [];
        foreach ($productIds as $productId) {
            foreach ($warehouses as $warehouse) {
                $free[$productId][$warehouse->id] = $this->inventory->sellableQuantity($productId, $warehouse->id);
            }
        }

        // Each line asks in the unit it is sold in; stock is free in base units.
        $factors = $this->unitFactorsFor($items);

        $need = [];
        foreach (array_values($items) as $index => $item) {
            $need[(int) $item['product_id']] = ($need[(int) $item['product_id']] ?? 0)
                + max(0, (int) $item['quantity']) * $factors[$index];
        }

        $rank = function (Warehouse $w) use ($preferredWarehouseId) {
            return [(int) $w->id === (int) $preferredWarehouseId ? 0 : 1, $w->is_primary ? 0 : 1, $w->id];
        };
        $ordered = $warehouses->sortBy($rank)->values();

        $single = $ordered->first(function (Warehouse $w) use ($need, $free) {
            foreach ($need as $productId => $quantity) {
                if (($free[$productId][$w->id] ?? 0) < $quantity) {
                    return false;
                }
            }

            return true;
        });

        $left = $free;
        $lines = [];

        foreach (array_values($items) as $index => $item) {
            $productId = (int) $item['product_id'];
            $factor = $factors[$index];
            $remaining = max(0, (int) $item['quantity']);
            $allocations = [];

            $sources = $single
                ? collect([$single])
                : $ordered->sortBy(fn (Warehouse $w) => [
                    (int) $w->id === (int) $preferredWarehouseId ? 0 : 1,
                    -($left[$productId][$w->id] ?? 0),
                    $w->id,
                ])->values();

            foreach ($sources as $warehouse) {
                if ($remaining <= 0) {
                    break;
                }
                $take = min($remaining, intdiv((int) ($left[$productId][$warehouse->id] ?? 0), $factor));
                if ($take <= 0) {
                    continue;
                }
                $allocations[] = ['warehouse_id' => $warehouse->id, 'quantity' => $take];
                $left[$productId][$warehouse->id] -= $take * $factor;
                $remaining -= $take;
            }

            $lines[] = [
                'index' => $index,
                'product_id' => $productId,
                'quantity' => (int) $item['quantity'],
                'allocations' => $allocations,
                'shortfall' => $remaining,
                // What each warehouse holds of this product for the order,
                // before any line takes its share — the figure the screen
                // shows beside each source.
                'available' => collect($free[$productId] ?? [])->map(fn ($q) => intdiv((int) $q, $factor))->all(),
            ];
        }

        return [
            'preferred_warehouse_id' => $single?->id ?? ($preferredWarehouseId ?: $ordered->first()?->id),
            'single_source' => (bool) $single,
            'warehouses' => $warehouses->map(fn (Warehouse $w) => [
                'id' => $w->id,
                'name' => $w->name,
                'is_primary' => (bool) $w->is_primary,
                'location_type' => $w->location_type,
            ])->values()->all(),
            'lines' => $lines,
        ];
    }

    /**
     * Base units per sold unit for each line of a not-yet-saved order, by
     * position. A unit that belongs to another product is ignored rather than
     * trusted, as when the line is saved.
     *
     * @param  array<int, array<string,mixed>>  $items
     * @return list<int>
     */
    private function unitFactorsFor(array $items): array
    {
        $items = array_values($items);
        $units = ProductUnit::whereIn('id', collect($items)->pluck('product_unit_id')->filter()->unique())
            ->get()
            ->keyBy('id');

        return array_map(function (array $item) use ($units) {
            $unit = $units->get((int) ($item['product_unit_id'] ?? 0));

            return $unit && (int) $unit->product_id === (int) $item['product_id']
                ? ProductUnit::stockFactorOf($unit->base_unit_multiplier)
                : 1;
        }, $items);
    }

    /**
     * Records the per-line warehouse plan a new or edited order was saved
     * with: the routings it draws on and each line's split.
     *
     * Goes through the same saveRoutings / saveSourcingPlan the order screen
     * uses, so a plan from the wizard is held to the same rules — active
     * warehouses, one for a pickup, every unit placed.
     *
     * @param  array<int, array<int,int>>  $plan  item id => [warehouse id => quantity]
     *
     * @throws RuntimeException
     */
    public function applyInitialPlan(SalesOrder $order, array $plan): void
    {
        $plan = array_filter($plan, fn ($sources) => array_sum($sources) > 0);
        if ($plan === []) {
            return;
        }

        $totals = [];
        foreach ($plan as $sources) {
            foreach ($sources as $warehouseId => $quantity) {
                $totals[(int) $warehouseId] = ($totals[(int) $warehouseId] ?? 0) + (int) $quantity;
            }
        }
        arsort($totals);

        // The order belongs to the warehouse supplying most of it, unless it
        // already has one among the sources.
        if (! $order->fulfillment_warehouse_id || ! isset($totals[(int) $order->fulfillment_warehouse_id])) {
            $order->fulfillment_warehouse_id = array_key_first($totals);
            $order->save();
        }

        $this->saveRoutings($order, array_keys($totals));
        $this->saveSourcingPlan($order->refresh(), $plan);
    }

    /** Sourcing may be changed until the goods leave; after that it is history. */
    public function sourcingEditable(SalesOrder $order): bool
    {
        return ! in_array((string) $order->status, [
            SalesOrder::STATUS_SHIPPED,
            SalesOrder::STATUS_DELIVERED,
            SalesOrder::STATUS_CANCELLED,
        ], true);
    }

    /**
     * Replaces the sourcing plan, moving any stock already held to match.
     *
     * @param  array<int,array<int,int>>  $plan  item id => [warehouse id => quantity]
     *
     * @throws RuntimeException
     */
    public function saveSourcingPlan(SalesOrder $order, array $plan): array
    {
        return DB::transaction(function () use ($order, $plan) {
            $order = SalesOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $order->load('items.product', 'items.allocations');

            if (! $this->sourcingEditable($order)) {
                throw new RuntimeException(
                    'لا يمكن تغيير مصدر البضاعة بعد شحن الطلب — ما خرج من المستودعات واقعة لا تُعدَّل.'
                );
            }

            $held = $this->holdsReservation($order);
            $fallback = (int) $order->fulfillment_warehouse_id;

            // Sourcing may only draw on the warehouses the order was routed
            // through. Without this the screen's restriction would be cosmetic:
            // a stale tab or a direct API call could still allocate to a
            // warehouse nobody chose, and the split would stop matching the
            // decision it is supposed to carry out.
            $this->assertSourcesAreRouted($order, $plan);

            // Everything currently held goes back first, so the new plan is
            // checked against true availability rather than against stock this
            // same order is sitting on.
            if ($held) {
                $this->releaseAll($order, $fallback);
            }

            foreach ($order->items as $item) {
                $requested = $plan[$item->id] ?? null;
                if ($requested === null) {
                    continue;
                }

                $total = array_sum($requested);
                if ($total !== (int) $item->quantity) {
                    throw new RuntimeException(sprintf(
                        'مجموع مصادر "%s" هو %d بينما الكمية المطلوبة %d.',
                        $item->product->name_ar ?? $item->product->name ?? ('#'.$item->product_id),
                        $total,
                        $item->quantity
                    ));
                }

                $item->allocations()->delete();

                foreach ($requested as $warehouseId => $quantity) {
                    if ((int) $quantity <= 0) {
                        continue;
                    }

                    $item->allocations()->create([
                        'warehouse_id' => (int) $warehouseId,
                        'quantity' => (int) $quantity,
                        'status' => 'pending',
                    ]);
                }
            }

            $order->load('items.allocations');

            // Re-taken against the new plan. A source that cannot cover its
            // share fails here, with the whole change rolled back — the old
            // plan and its holds survive intact rather than being half-applied.
            if ($held) {
                $this->reserveAll($order, $fallback);
            }

            return $this->sourcingPlan($order->refresh());
        });
    }

    /* ------------------------------------------------------------------ *
     * Stage history and follow-up
     * ------------------------------------------------------------------ */

    /**
     * Keeps the order as it stands as a revision, and moves the order on to the
     * next revision number. Called before an edit past confirmation rewrites
     * it, so the version the customer (and the warehouse) were working from is
     * never lost. Returns null until the revisions table exists.
     */
    public function snapshotRevision(SalesOrder $order, ?string $note = null): ?SalesOrderRevision
    {
        if (! self::versioningReady()) {
            return null;
        }

        $order->loadMissing('items.product', 'items.variant', 'items.productUnit', 'items.allocations');
        $current = max(1, (int) $order->revision);

        $header = collect($order->getAttributes())
            ->only([
                'order_number', 'customer_id', 'status', 'order_date', 'expected_delivery',
                'fulfillment_type', 'fulfillment_warehouse_id', 'assigned_employee_id',
                'subtotal', 'discount', 'discount_percent', 'tax', 'tax_percent',
                'shipping_cost', 'total', 'shipping_address', 'notes',
            ])
            ->all();
        $header['customer_name'] = $order->customer?->name;

        $lines = $order->items->map(fn ($item) => [
            'product_id' => (int) $item->product_id,
            'product_name' => $item->product?->name_ar ?: ($item->product?->name_en ?: $item->description),
            'product_sku' => $item->variant?->sku ?: $item->product?->sku,
            'product_variant_id' => $item->product_variant_id,
            'variant_name' => $item->variant
                ? trim(implode(' ', array_filter([$item->variant->color, $item->variant->size, $item->variant->material]))) ?: null
                : null,
            'product_unit_id' => $item->product_unit_id,
            'unit_name' => $item->unit_name ?: ($item->productUnit?->name_ar ?: $item->productUnit?->name),
            'unit_multiplier' => (float) ($item->unit_multiplier ?: 1),
            'quantity' => (float) $item->quantity,
            'unit_price' => (float) $item->unit_price,
            'discount' => (float) $item->discount,
            'tax' => (float) $item->tax,
            'total' => (float) ($item->total ?? ((float) $item->unit_price * (float) $item->quantity - (float) $item->discount + (float) $item->tax)),
            'allocations' => $item->allocations->map(fn ($a) => [
                'warehouse_id' => (int) $a->warehouse_id,
                'quantity' => (int) $a->quantity,
            ])->values()->all(),
        ])->values()->all();

        $revision = SalesOrderRevision::create([
            'sales_order_id' => $order->id,
            'revision' => $current,
            'status' => (string) $order->status,
            'subtotal' => (float) $order->subtotal,
            'discount' => (float) $order->discount,
            'tax' => (float) $order->tax,
            'shipping_cost' => (float) $order->shipping_cost,
            'total' => (float) $order->total,
            'snapshot' => ['header' => $header, 'items' => $lines],
            'note' => $note !== null && trim($note) !== '' ? trim($note) : null,
            'replaced_by' => auth()->id(),
        ]);

        $order->forceFill(['revision' => $current + 1])->saveQuietly();

        return $revision;
    }

    /** Whether the revisions migration has run on this database. */
    public static function versioningReady(): bool
    {
        static $ready = null;

        return $ready ??= Schema::hasTable('sales_order_revisions');
    }

    /** Appends one row to the order's stage history. Never updates an existing one. */
    private function recordHistory(SalesOrder $order, ?string $from, string $to, ?string $note, array $effects): void
    {
        SalesOrderStatusHistory::create([
            'sales_order_id' => $order->id,
            'from_status' => $from,
            'to_status' => $to,
            'note' => $note ? trim($note) : null,
            // Only the summary keys; the documents themselves are the record.
            'effects' => $effects ?: null,
            'user_id' => auth()->id(),
        ]);
    }

    /**
     * How the order is doing against the clock.
     *
     * Status alone says where an order is, never how long it has been stuck
     * there — so an order confirmed three weeks ago and never picked looked
     * exactly like one confirmed this morning. These are the figures a follow-up
     * screen needs to tell them apart.
     *
     * @return array<string,mixed>
     */
    /**
     * How long each open stage may sit before the order is called stalled: a
     * pending order is waiting on a decision, a shipped one on a courier. The
     * list's "needs attention" filter reads the same numbers.
     */
    public const STALL_DAYS = [
        SalesOrder::STATUS_PENDING => 2,
        SalesOrder::STATUS_CONFIRMED => 3,
        SalesOrder::STATUS_PROCESSING => 2,
        SalesOrder::STATUS_SHIPPED => 7,
    ];

    public function followUp(SalesOrder $order): array
    {
        $status = (string) $order->status;
        $isOpen = ! in_array($status, [SalesOrder::STATUS_DELIVERED, SalesOrder::STATUS_CANCELLED], true);

        // When the order last moved. Falls back to when it was raised, so an
        // order that has never moved still ages from a real date. A list can
        // hand the last move in as `stage_since_at` rather than cost a query
        // per row.
        $attributes = $order->getAttributes();
        $since = array_key_exists('stage_since_at', $attributes)
            ? ($attributes['stage_since_at'] ? Carbon::parse($attributes['stage_since_at']) : null)
            : SalesOrderStatusHistory::where('sales_order_id', $order->id)->latest('id')->value('created_at');
        $since ??= $order->created_at;

        // Copies throughout: startOfDay() changes the date in place, and these
        // are the order's own attributes — the list then showed every order as
        // raised at midnight.
        $daysInStage = $since ? (int) $since->copy()->startOfDay()->diffInDays(now()->startOfDay()) : 0;

        $expected = $order->expected_delivery?->copy();
        $isOverdue = $isOpen && $expected && $expected->isBefore(now()->startOfDay());
        $daysOverdue = $isOverdue ? (int) $expected->startOfDay()->diffInDays(now()->startOfDay()) : 0;

        $threshold = self::STALL_DAYS[$status] ?? null;

        $isStalled = $threshold !== null && $daysInStage > $threshold;

        $reasons = [];
        if ($isOverdue) {
            $reasons[] = 'تجاوز موعد التسليم المتوقع بـ '.$daysOverdue.' يوم';
        }
        if ($isStalled) {
            $reasons[] = 'متوقف في مرحلة "'.$this->statusLabel($status).'" منذ '.$daysInStage.' يوم';
        }

        return [
            'days_in_stage' => $daysInStage,
            'stage_since' => $since?->toDateTimeString(),
            'is_open' => $isOpen,
            'is_overdue' => $isOverdue,
            'days_overdue' => $daysOverdue,
            'is_stalled' => $isStalled,
            'stage_threshold_days' => $threshold,
            'needs_attention' => $isOverdue || $isStalled,
            'attention_reasons' => $reasons,
        ];
    }

    /* ------------------------------------------------------------------ *
     * Diagnostics
     * ------------------------------------------------------------------ */

    /**
     * What is inconsistent about this order right now.
     *
     * An order can look complete on screen — delivered, invoiced, stock gone —
     * while the ledger never received the revenue behind it. Nothing surfaced
     * that: the figures each looked right on their own screen and only
     * disagreed when someone read the income statement. These checks compare
     * the order against the three records that are supposed to follow it, and
     * say plainly which one is missing and what to do about it.
     *
     * @return array<int,array{level:string,code:string,title:string,detail:string,action:?string}>
     */
    public function diagnose(SalesOrder $order): array
    {
        $order->loadMissing('items.product', 'customer');

        $issues = [];
        $status = (string) $order->status;
        $isConfirmed = ! in_array($status, [SalesOrder::STATUS_PENDING, SalesOrder::STATUS_CANCELLED], true);
        $hasShipped = in_array($status, self::SHIPPED_STAGES, true);

        $invoice = $this->existingInvoice($order);

        $add = function (string $level, string $code, string $title, string $detail, ?string $action = null) use (&$issues) {
            $issues[] = compact('level', 'code', 'title', 'detail', 'action');
        };

        /* ---- The invoice ---- */

        if ($isConfirmed && ! $invoice) {
            $add('error', 'invoice_missing', 'لا توجد فاتورة لهذا الطلب',
                'الطلب مؤكد لكن لم تُنشأ له فاتورة مبيعات، فالإيراد غير مثبت والعميل غير مدين به.',
                'أعد تأكيد الطلب لإنشاء الفاتورة وترحيل قيدها.');
        }

        if ($invoice) {
            $posted = JournalEntryHeader::where('posting_key', 'invoice:'.$invoice->id)->exists();

            if (! $posted) {
                $add('error', 'invoice_not_posted', 'الفاتورة غير مُرحَّلة إلى دفتر الأستاذ',
                    'الفاتورة '.$invoice->invoice_number.' بقيمة '.format_amount((float) $invoice->total)
                        .' غير موجودة في القيود، فالإيراد لا يظهر في قائمة الدخل بينما تظهر تكلفته.',
                    'رحِّل الفاتورة إلى دفتر الأستاذ لتتطابق الإيرادات مع التكاليف.');
            }

            if (abs((float) $invoice->total - (float) $order->total) > 0.01) {
                $add('error', 'invoice_total_mismatch', 'إجمالي الفاتورة لا يطابق إجمالي الطلب',
                    'الطلب '.format_amount((float) $order->total).' والفاتورة '
                        .format_amount((float) $invoice->total).'.',
                    'راجع بنود الفاتورة أو أعد إثباتها من الطلب.');
            }
        }

        /* ---- The stock ---- */

        $movements = $this->movementsFor($order)->where('reference', 'sales_order');

        if ($hasShipped) {
            if ($movements->count() < $order->items->count()) {
                $add('error', 'movements_incomplete', 'حركات المخزون ناقصة',
                    'الطلب مشحون لكن عدد حركات الإخراج ('.$movements->count().') أقل من عدد الأصناف ('
                        .$order->items->count().').',
                    'راجع سجل الحركات المخزنية لهذا الطلب.');
            }

            $cogsPosted = JournalEntryHeader::where('posting_key', 'so_cogs:'.$order->id)->exists();
            if (! $cogsPosted) {
                $add('error', 'cogs_not_posted', 'تكلفة البضاعة المباعة غير مسجَّلة',
                    'خرجت البضاعة من المستودع دون قيد تكلفة، فمجمل الربح مبالغ فيه بمقدار تكلفة هذا الطلب.',
                    'تحقق من تسعير تكلفة المنتجات ثم أعد ترحيل قيد التكلفة.');
            }
        }

        // Cost price drives the COGS entry; a zero cost silently books the sale
        // at full margin.
        // Orphaned lines are excluded: they have no product to price, and the
        // check above already says so. Reading through a null product here also
        // emitted a warning per line on every diagnose() call.
        $unpriced = $order->items->filter(
            fn ($i) => $i->product !== null && (float) ($i->product->cost_price ?? 0) <= 0
        );

        if ($unpriced->isNotEmpty() && $isConfirmed) {
            $add('warning', 'cost_price_missing', 'أصناف بلا سعر تكلفة',
                $unpriced->count().' من أصناف الطلب لا يحمل سعر تكلفة، فتكلفة البضاعة المباعة تُحتسب صفراً لها ويظهر هامش الربح أعلى من حقيقته.',
                'أدخل سعر تكلفة هذه الأصناف: '.$unpriced->take(3)
                    ->map(fn ($i) => $this->itemLabel($i))
                    ->implode('، ').($unpriced->count() > 3 ? ' وغيرها' : '').'.');
        }

        // A confirmed order with no picking list means nobody has been told to
        // fetch the goods — the sale is committed but the warehouse never heard.
        //
        // Checked per routed warehouse, not once for the order: a split order
        // with a list at only one of its two sources looked perfectly served
        // while the other building had been told nothing.
        if ($this->holdsReservation($order)) {
            $instructed = $this->picking->activePickingLists($order)->pluck('warehouse_id')
                ->map(fn ($id) => (int) $id)->all();

            $uninstructed = collect(array_keys($this->pickingPlanFor($order, (int) $order->fulfillment_warehouse_id)))
                ->reject(fn ($warehouseId) => in_array((int) $warehouseId, $instructed, true))
                ->map(fn ($warehouseId) => Warehouse::find($warehouseId)?->name ?? ('#'.$warehouseId))
                ->values();

            if ($uninstructed->isNotEmpty()) {
                $add('warning', 'picking_list_missing', 'لا توجد قائمة تجهيز لهذا الطلب',
                    'الطلب مؤكد لكن لم تُنشأ قائمة تجهيز في '.$uninstructed->implode('، ')
                        .'، فلن يصل ذلك المستودع أمر بسحب الأصناف من الرفوف.',
                    'أعد تأكيد الطلب لإنشاء القائمة، أو أنشئها يدوياً من شاشة WMS.');
            }
        }

        // Checked before the reservation, and reported instead of it for these
        // lines: a product that no longer exists is the *reason* nothing is
        // held, and leading with the symptom sent operators to re-route an
        // order that no warehouse could ever cover.
        $orphaned = $this->itemsWithMissingProduct($order);

        if ($orphaned->isNotEmpty()) {
            $add('error', 'product_missing', 'أصناف الطلب لم تعد موجودة في الكتالوج',
                $orphaned->count().' من بنود هذا الطلب تشير إلى منتجات محذوفة — غالباً بعد حذف الكتالوج '
                    .'وإعادة استيراده بمعرّفات جديدة. البند بلا رصيد في أي مستودع، فلا يمكن حجزه ولا '
                    .'تجهيزه ولا شحنه ولا احتساب تكلفته: '.$orphaned->take(3)->implode('، ')
                    .($orphaned->count() > 3 ? ' وغيرها' : '').'.',
                'أعد ربط البنود بالمنتجات الحالية، أو ألغِ الطلب وأنشئه من جديد. '
                    .'إعادة التأكيد أو تغيير المستودع لن تُجديا هنا.');
        }

        if ($this->holdsReservation($order)) {
            $unreserved = $this->itemsWithNoReservation($order);

            if ($unreserved->isNotEmpty()) {
                $add('warning', 'reservation_missing', 'أصناف بلا حجز في مستودع التنفيذ',
                    'الطلب مؤكد لكن لا توجد أي كمية محجوزة من '.$unreserved->count()
                        .' من أصنافه في المستودع الذي ستُسحب منه، فقد تُباع لطلب آخر قبل الشحن: '
                        .$unreserved->take(3)->implode('، ').($unreserved->count() > 3 ? ' وغيرها' : '').'.',
                    'أعد توجيه الطلب إلى مستودع يغطيه، أو أعد تأكيده ليُعاد الحجز.');
            }
        }

        /* ---- The money ---- */

        if ($invoice) {
            $due = round((float) $invoice->total - (float) $invoice->paid_amount, 2);

            if ($due > 0.01 && $hasShipped) {
                $add('info', 'invoice_unpaid', 'الفاتورة غير محصَّلة',
                    'المتبقي على العميل '.format_amount($due).' من أصل '
                        .format_amount((float) $invoice->total).'.',
                    'سجّل دفعة من شاشة المدفوعات.');
            }
        }

        return $issues;
    }

    /**
     * Lines this order is holding nothing for, at the place it plans to take
     * them from.
     *
     * `warehouse_inventory.reserved_quantity` is a single aggregate with no link
     * back to the order that placed the hold, so "is *my* reservation intact?"
     * is not a question this schema can answer — comparing the order's quantity
     * against that total credits it with holds belonging to other orders and
     * reports covered when it is not.
     *
     * Only the one-directional inference is sound: a reservation of zero means
     * nothing is held for anybody, this order included. That yields no false
     * alarms, at the cost of staying silent on partial shortfalls — which is the
     * right trade for a panel whose value rests on being believed.
     *
     * Measured per planned source, not against the order's own warehouse. A line
     * topped up from the main warehouse is held *there*, and checking the branch
     * for it would report a missing reservation that is sitting safely one
     * warehouse over — the exact false alarm the paragraph above promises not to
     * raise.
     *
     * Lines whose product no longer exists are left out: they are reported by
     * their own check, which explains the real cause and gives advice that can
     * actually be followed.
     *
     * @return Collection<int,string> product names
     */
    private function itemsWithNoReservation(SalesOrder $order)
    {
        $order->loadMissing('items.allocations');

        $fallback = (int) $order->fulfillment_warehouse_id;

        $live = $order->items->filter(fn ($i) => $i->product !== null);

        if (! $fallback) {
            return $live->map(fn ($i) => $this->itemLabel($i))->values();
        }

        $reserved = WarehouseInventory::whereIn('product_id', $live->pluck('product_id'))
            ->get(['warehouse_id', 'product_id', 'reserved_quantity'])
            ->groupBy('warehouse_id')
            ->map(fn ($rows) => $rows->pluck('reserved_quantity', 'product_id'));

        return $live
            ->filter(function ($item) use ($fallback, $reserved) {
                foreach ($this->shipmentSourcesFor($item, $fallback) as $sourceId => $quantity) {
                    if ($quantity <= 0) {
                        continue;
                    }

                    // Held somewhere it is planned to come from is enough. The
                    // check is deliberately generous for the reason above.
                    if ((int) ($reserved[$sourceId][$item->product_id] ?? 0) > 0) {
                        return false;
                    }
                }

                return true;
            })
            ->map(fn ($i) => $this->itemLabel($i))
            ->values();
    }

    /**
     * Lines pointing at a product that is no longer in the catalogue.
     *
     * Deleting and re-importing the product list leaves older orders holding
     * ids that resolve to nothing. Such a line has no stock row anywhere, so it
     * cannot be reserved, picked, shipped or costed — and it read as an ordinary
     * missing reservation, which sent the operator off to re-route or re-confirm
     * an order that no warehouse on earth could cover.
     *
     * @return Collection<int,string>
     */
    private function itemsWithMissingProduct(SalesOrder $order)
    {
        return $order->items
            ->filter(fn ($i) => $i->product === null)
            ->map(fn ($i) => $i->description ?: ('#'.$i->product_id))
            ->values();
    }

    private function itemLabel($item): string
    {
        return $item->product->name_ar ?? $item->product->name ?? ('#'.$item->product_id);
    }

    /** The order's live picking list, for the detail screen. */
    public function pickingListFor(SalesOrder $order): ?PickingList
    {
        return $this->picking->activePickingList($order)?->load(['items.product:id,sku,name_ar,name_en', 'items.bin', 'picker:id,name', 'warehouse:id,name']);
    }

    /**
     * Every picking list the order has raised — one per warehouse it is routed
     * to. A split order is two picking jobs, and showing only one of them hides
     * half the work from whoever is chasing the order.
     */
    public function pickingListsFor(SalesOrder $order)
    {
        return $this->picking->activePickingLists($order)
            ->load(['items.product:id,sku,name_ar,name_en', 'items.bin', 'picker:id,name', 'warehouse:id,name']);
    }

    /** Stock movements this order has produced, for the detail screen. */
    public function movementsFor(SalesOrder $order)
    {
        // `source` is a varchar; compare as string so MySQL/SQLite never miss a
        // movement written for this order id.
        return StockMovement::with('warehouse')
            ->whereIn('reference', ['sales_order', 'sales_order_cancelled'])
            ->where('source', (string) $order->id)
            ->orderBy('id')
            ->get();
    }
}
