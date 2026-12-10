<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The nine management KPIs from the ERP study (section 12), read-only.
 *
 * Every figure is computed from live tables over a trailing window; a metric
 * with no data returns null rather than a misleading zero.
 */
class KpiService
{
    public function all(int $days = 90, int $deadStockDays = 90): array
    {
        $from = now()->subDays($days);

        return [
            'period_days' => $days,
            'generated_at' => now()->toIso8601String(),
            'kpis' => [
                'inventory_accuracy' => $this->inventoryAccuracy($from),
                'dso' => $this->dso($from, $days),
                'order_to_invoice_hours' => $this->orderToInvoiceHours($from),
                'stockout_rate' => $this->stockoutRate(),
                'dead_stock_value' => $this->deadStock($deadStockDays),
                'gross_margin' => $this->grossMargin($from),
                'clean_posting_rate' => $this->cleanPostingRate($from),
                'duplicate_field_orders' => $this->duplicateFieldOrders($from),
                'field_order_to_invoice_hours' => $this->fieldOrderToInvoiceHours($from),
            ],
        ];
    }

    /** Share of counted lines whose count matched the system quantity. */
    public function inventoryAccuracy($from): array
    {
        $row = DB::table('cycle_count_items as i')
            ->join('cycle_counts as c', 'c.id', '=', 'i.cycle_count_id')
            ->whereNotNull('i.counted_quantity')
            ->where('c.created_at', '>=', $from)
            ->selectRaw('COUNT(*) as line_count, SUM(CASE WHEN i.variance = 0 THEN 1 ELSE 0 END) as matched')
            ->first();

        $lines = (int) $row->line_count;

        return [
            'value' => $lines ? round($row->matched / $lines * 100, 1) : null,
            'unit' => '%',
            'sample' => $lines,
            'goal' => 'high',
        ];
    }

    /** Days sales outstanding: open receivables over credit sales, scaled to the window. */
    public function dso($from, int $days): array
    {
        $open = (float) DB::table('invoices')
            ->where('status', '!=', 'cancelled')->where('due_amount', '>', 0)->sum('due_amount');
        $sales = (float) DB::table('invoices')
            ->where('status', '!=', 'cancelled')->where('created_at', '>=', $from)->sum('total');

        $overdue = (float) DB::table('invoices')
            ->where('status', '!=', 'cancelled')->where('due_amount', '>', 0)
            ->whereNotNull('due_date')->where('due_date', '<', now()->toDateString())->sum('due_amount');

        return [
            'value' => $sales > 0 ? round($open / $sales * $days, 1) : null,
            'unit' => 'days',
            'open_receivables' => round($open, 2),
            'overdue_receivables' => round($overdue, 2),
            'goal' => 'low',
        ];
    }

    /** Average hours from a sales order being created to its invoice being created. */
    public function orderToInvoiceHours($from): array
    {
        $row = DB::table('invoices as i')
            ->join('sales_orders as o', 'o.id', '=', 'i.sales_order_id')
            ->where('i.created_at', '>=', $from)
            ->selectRaw('COUNT(*) as n, AVG(' . $this->minutesBetween('o.created_at', 'i.created_at') . ') as mins')
            ->first();

        return [
            'value' => $row->n ? round(max(0, $row->mins) / 60, 1) : null,
            'unit' => 'hours',
            'sample' => (int) $row->n,
            'goal' => 'low',
        ];
    }

    /** Share of active, stock-tracked products with nothing available in any warehouse. */
    public function stockoutRate(): array
    {
        $active = DB::table('products')->where('is_active', 1)->count();
        $out = DB::table('products as p')
            ->where('p.is_active', 1)
            ->whereRaw('COALESCE((SELECT SUM(w.available_quantity) FROM warehouse_inventory w WHERE w.product_id = p.id), 0) <= 0')
            ->count();

        return [
            'value' => $active ? round($out / $active * 100, 1) : null,
            'unit' => '%',
            'out_of_stock' => $out,
            'active_products' => $active,
            'goal' => 'low',
        ];
    }

    /** Value of stock on hand for products that have not moved out in N days. */
    public function deadStock(int $days): array
    {
        $cutoff = now()->subDays($days);

        $rows = DB::table('warehouse_inventory as w')
            ->join('products as p', 'p.id', '=', 'w.product_id')
            ->where('w.quantity', '>', 0)
            ->whereNotExists(function ($q) use ($cutoff) {
                $q->select(DB::raw(1))->from('stock_movements as m')
                    ->whereColumn('m.product_id', 'w.product_id')
                    ->where('m.movement_type', 'out')
                    ->where('m.created_at', '>=', $cutoff);
            })
            ->selectRaw('COUNT(DISTINCT w.product_id) as products, SUM(w.quantity * COALESCE(NULLIF(w.cost_basis, 0), p.cost_price, 0)) as value')
            ->first();

        return [
            'value' => round((float) $rows->value, 2),
            'unit' => 'currency',
            'products' => (int) $rows->products,
            'window_days' => $days,
            'goal' => 'low',
        ];
    }

    /** Gross margin on invoice lines that carry a recorded cost. */
    public function grossMargin($from): array
    {
        $row = DB::table('invoice_items as it')
            ->join('invoices as i', 'i.id', '=', 'it.invoice_id')
            ->where('i.status', '!=', 'cancelled')
            ->where('i.created_at', '>=', $from)
            ->where('it.total_cost', '>', 0)
            ->selectRaw('SUM(it.total_price) as revenue, SUM(it.total_cost) as cost')
            ->first();

        $revenue = (float) $row->revenue;

        return [
            'value' => $revenue > 0 ? round(($revenue - $row->cost) / $revenue * 100, 1) : null,
            'unit' => '%',
            'revenue' => round($revenue, 2),
            'by_product' => $this->marginBreakdown($from, 'product'),
            'by_branch' => $this->marginBreakdown($from, 'branch'),
            'goal' => 'high',
        ];
    }

    /** Margin per product (top 10 by revenue) or per warehouse/branch, costed lines only. */
    private function marginBreakdown($from, string $by): array
    {
        $q = DB::table('invoice_items as it')
            ->join('invoices as i', 'i.id', '=', 'it.invoice_id')
            ->where('i.status', '!=', 'cancelled')
            ->where('i.created_at', '>=', $from)
            ->where('it.total_cost', '>', 0);

        if ($by === 'product') {
            $q->leftJoin('products as p', 'p.id', '=', 'it.product_id')
                ->groupBy('it.product_id', 'p.name_ar')
                ->selectRaw('it.product_id as id, p.name_ar as name');
        } else {
            $q->leftJoin('warehouses as w', 'w.id', '=', DB::raw('COALESCE(it.warehouse_id, i.warehouse_id)'))
                ->groupBy('w.id', 'w.name')
                ->selectRaw('w.id as id, w.name as name');
        }

        return $q->selectRaw('SUM(it.total_price) as revenue, SUM(it.total_cost) as cost')
            ->orderByDesc('revenue')->limit(10)->get()
            ->map(fn ($r) => [
                'id' => $r->id,
                'name' => $r->name,
                'revenue' => round((float) $r->revenue, 2),
                'margin' => $r->revenue > 0 ? round(($r->revenue - $r->cost) / $r->revenue * 100, 1) : null,
            ])->all();
    }

    /** Share of document-linked journal entries that were never reversed or hand-corrected. */
    public function cleanPostingRate($from): array
    {
        $base = DB::table('journal_entry_headers as j')
            ->whereNull('j.deleted_at')->whereNull('j.reversal_of_id')
            ->whereNotNull('j.reference_type')->where('j.created_at', '>=', $from);

        $total = (clone $base)->count();
        $reversed = (clone $base)->where('j.status', 'reversed')->count();

        return [
            'value' => $total ? round(($total - $reversed) / $total * 100, 1) : null,
            'unit' => '%',
            'sample' => $total,
            'reversed' => $reversed,
            'goal' => 'high',
        ];
    }

    /** Orders that arrived twice from a phone: same external id, or same customer, device time and total. */
    public function duplicateFieldOrders($from): array
    {
        $extras = fn (string $notNull, array $keys) => (int) DB::query()->fromSub(
            DB::table('sales_orders')->where('created_at', '>=', $from)->whereNotNull($notNull)
                ->selectRaw('COUNT(*) - 1 as extra')->groupBy($keys)->havingRaw('COUNT(*) > 1'),
            'd'
        )->sum('extra');

        $byExternal = $extras('external_order_id', ['channel_id', 'external_order_id']);
        $byDevice = $extras('device_created_at', ['customer_id', 'device_created_at', 'total']);

        return [
            'value' => $byExternal + $byDevice,
            'unit' => 'orders',
            'goal' => 'zero',
        ];
    }

    /** Average hours from the phone creating an order to its invoice being posted. */
    public function fieldOrderToInvoiceHours($from): array
    {
        $row = DB::table('sales_orders as o')
            ->join('invoices as i', 'i.sales_order_id', '=', 'o.id')
            ->whereNotNull('o.device_created_at')->where('i.created_at', '>=', $from)
            ->selectRaw('COUNT(*) as n, AVG(' . $this->minutesBetween('o.device_created_at', 'i.created_at') . ') as mins')
            ->first();

        return [
            'value' => $row->n ? round(max(0, $row->mins) / 60, 1) : null,
            'unit' => 'hours',
            'sample' => (int) $row->n,
            'goal' => 'low',
        ];
    }

    /** Minutes from $from to $to, in whichever SQL dialect the connection speaks. */
    private function minutesBetween(string $from, string $to): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? "(julianday({$to}) - julianday({$from})) * 1440"
            : "TIMESTAMPDIFF(MINUTE, {$from}, {$to})";
    }
}
