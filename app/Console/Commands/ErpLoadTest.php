<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Read-only data-volume check: times the queries the ERP leans on most, N
 * times each, and fails if any p95 exceeds the budget. Safe on production —
 * it only reads.
 */
class ErpLoadTest extends Command
{
    protected $signature = 'erp:load-test {--runs=30} {--budget-ms=500}';

    protected $description = 'Time the hottest read queries against the current data volume (read-only)';

    public function handle(): int
    {
        $queries = [
            'stock by warehouse' => 'select warehouse_id, sum(quantity) q, sum(reserved_quantity) r from warehouse_inventory group by warehouse_id',
            'open invoices' => "select customer_id, sum(total - paid_amount) due from invoices where status <> 'cancelled' group by customer_id",
            'ledger balances' => 'select account_id, sum(debit) d, sum(credit) c from journal_entry_lines group by account_id',
            'recent movements' => 'select * from stock_movements order by id desc limit 200',
            'open orders' => "select status, count(*) c from sales_orders group by status",
        ];

        $runs = max(1, (int) $this->option('runs'));
        $budget = (float) $this->option('budget-ms');
        $failed = false;
        $rows = [];

        foreach ($queries as $label => $sql) {
            $times = [];
            for ($i = 0; $i < $runs; $i++) {
                $t = hrtime(true);
                DB::select($sql);
                $times[] = (hrtime(true) - $t) / 1e6;
            }
            sort($times);
            $p95 = $times[(int) floor(0.95 * (count($times) - 1))];
            $failed = $failed || $p95 > $budget;
            $rows[] = [$label, round(array_sum($times) / count($times), 1), round($p95, 1), $p95 > $budget ? 'SLOW' : 'ok'];
        }

        $this->table(['query', 'avg ms', 'p95 ms', ''], $rows);

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
