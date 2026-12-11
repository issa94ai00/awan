<?php

use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * ERP study §7 / Phase 4: a data-volume check. Seeds a realistic ledger of
 * invoices and stock movements in bulk and times the list, report and KPI
 * endpoints a manager opens every morning. It guards against a query that
 * is fine on a demo database and falls over on a year of trade.
 *
 * Scale and budget come from the environment so CI stays quick and a real
 * run can go bigger:
 *   LOAD_INVOICES=50000 LOAD_MOVEMENTS=100000 LOAD_JOURNALS=100000 LOAD_BUDGET_MS=3000 \
 *     php artisan test --group=load
 */
beforeEach(function () {
    $this->admin = User::factory()->create([
        'is_admin' => true,
        'role_id' => Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'admin'])->id,
    ]);
    $this->product = Product::create(['name_ar' => 'صنف حجم', 'sku' => 'SKU-LOAD', 'price' => 10, 'cost_price' => 4]);
});

function seedInBulk(string $table, int $rows, callable $make, int $chunk = 500): void
{
    for ($i = 0; $i < $rows; $i += $chunk) {
        $batch = [];
        for ($j = $i; $j < min($i + $chunk, $rows); $j++) {
            $batch[] = $make($j);
        }
        DB::table($table)->insert($batch);
    }
}

function timedGet($test, string $url): array
{
    $start = hrtime(true);
    $response = $test->actingAs($test->admin)->getJson($url);
    $ms = (hrtime(true) - $start) / 1e6;

    return [$response, $ms];
}

test('key lists, reports and KPIs stay inside the time budget at volume', function () {
    $invoices = (int) env('LOAD_INVOICES', 5000);
    $movements = (int) env('LOAD_MOVEMENTS', 10000);
    $budgetMs = (int) env('LOAD_BUDGET_MS', 3000);
    $pid = $this->product->id;

    // Customers and suppliers, so aging and statements have parties to group by.
    seedInBulk('customers', 200, fn ($i) => ['name' => 'عميل حجم '.$i, 'created_at' => now(), 'updated_at' => now()]);
    $customerIds = DB::table('customers')->pluck('id')->all();

    seedInBulk('invoices', $invoices, function ($i) use ($customerIds) {
        $at = now()->subDays($i % 365)->toDateTimeString();
        $paid = $i % 3 === 0;

        return [
            'invoice_number' => 'LOAD-'.$i,
            'customer_id' => $customerIds[$i % count($customerIds)],
            'subtotal' => 100, 'tax' => 0, 'discount' => 0, 'total' => 100,
            'paid_amount' => $paid ? 100 : 0,
            'due_amount' => $paid ? 0 : 100,
            'due_date' => now()->subDays(($i % 365) - 30)->toDateString(),
            'status' => $paid ? 'paid' : 'pending',
            'created_at' => $at, 'updated_at' => $at,
        ];
    });

    // A ledger: balanced two-line entries across a small chart of accounts.
    $types = ['asset', 'liability', 'equity', 'revenue', 'expense'];
    seedInBulk('ledger_accounts', 25, fn ($i) => [
        'code' => 'L'.(1000 + $i), 'name' => 'حساب حجم '.$i, 'type' => $types[$i % 5],
        'account_type' => $types[$i % 5], 'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $accountIds = DB::table('ledger_accounts')->pluck('id')->all();

    $journals = (int) env('LOAD_JOURNALS', $invoices * 2);
    seedInBulk('journal_entry_headers', $journals, function ($i) {
        $at = now()->subDays($i % 365)->toDateTimeString();

        return [
            'entry_number' => 'JE-LOAD-'.$i, 'entry_date' => substr($at, 0, 10),
            'source_module' => 'load', 'status' => 'posted',
            'total_debit' => 100, 'total_credit' => 100,
            'created_at' => $at, 'updated_at' => $at,
        ];
    });
    $headerIds = DB::table('journal_entry_headers')->orderBy('id')->pluck('id')->all();

    seedInBulk('journal_entry_lines', $journals * 2, function ($i) use ($headerIds, $accountIds) {
        $header = $headerIds[intdiv($i, 2)];
        $debit = $i % 2 === 0;

        return [
            'journal_entry_header_id' => $header,
            'account_id' => $accountIds[($i + ($debit ? 0 : 7)) % count($accountIds)],
            'debit' => $debit ? 100 : 0, 'credit' => $debit ? 0 : 100,
            'created_at' => now(), 'updated_at' => now(),
        ];
    }, 1000);

    // The sales report reads sales orders, not invoices, so seed those too.
    seedInBulk('sales_orders', $invoices, function ($i) {
        $at = now()->subDays($i % 365)->toDateTimeString();

        return [
            'order_number' => 'LOAD-SO-'.$i,
            'created_at' => $at, 'updated_at' => $at,
        ];
    });

    seedInBulk('stock_movements', $movements, function ($i) use ($pid) {
        $at = now()->subDays($i % 365)->toDateTimeString();

        return [
            'product_id' => $pid,
            'movement_type' => $i % 2 === 0 ? 'in' : 'out',
            'quantity' => 1 + $i % 20,
            'created_at' => $at, 'updated_at' => $at,
        ];
    });

    expect(DB::table('invoices')->count())->toBe($invoices);
    expect(DB::table('journal_entry_lines')->count())->toBe($journals * 2);

    $slow = [];
    foreach ([
        '/api/v1/invoices',
        '/api/v1/invoices?status=paid',
        '/api/v1/admin/inventory/movements',
        '/api/v1/admin/reports/sales/summary',
        '/api/v1/analytics/kpis',
        '/api/v1/admin/accounting/journal-entries',
        '/api/v1/admin/accounting/trial-balance',
        '/api/v1/admin/accounting/balance-sheet',
        '/api/v1/admin/accounting/income-statement',
        '/api/v1/admin/accounting/aging',
        '/api/v1/admin/accounting/aging?documents=0',
        '/api/v1/admin/accounting/aging/documents?party_id='.$customerIds[0],
        '/api/v1/admin/accounting/account-statement?account_id='.$accountIds[0],
        '/api/v1/admin/customers/'.$customerIds[0].'/statement',
    ] as $url) {
        [$response, $ms] = timedGet($this, $url);
        expect($response->status())->toBeLessThan(500, "$url returned ".$response->status());
        fwrite(STDERR, sprintf("  load %-45s %5d ms  %6d KB (HTTP %d)\n", $url, $ms, strlen($response->getContent()) / 1024, $response->status()));
        if ($ms > $budgetMs) {
            $slow[] = sprintf('%s took %d ms (budget %d)', $url, $ms, $budgetMs);
        }
    }

    expect($slow)->toBe([], implode('; ', $slow));
})->group('load');

/**
 * Write path: records many payments through the real PaymentRecorder against a
 * sizeable existing ledger, then proves nothing drifted. Runs on the in-memory
 * test database only. LOAD_PAYMENTS sets the count; LOAD_WRITE_BUDGET_MS the
 * allowed average per payment.
 */
test('recording payments at volume stays fast and keeps the ledger balanced', function () {
    $count = (int) env('LOAD_PAYMENTS', 200);
    $budgetMs = (int) env('LOAD_WRITE_BUDGET_MS', 400);

    $customer = \App\Models\Customer::create(['name' => 'عميل كتابة', 'phone' => '+966500009999', 'status' => 'نشط', 'balance' => 0]);
    $recorder = app(\App\Services\Sales\PaymentRecorder::class);

    // Pre-existing ledger so posting is not measured against an empty table.
    seedInBulk('journal_entry_headers', (int) env('LOAD_JOURNALS', 5000), fn ($i) => [
        'entry_number' => 'JE-W-'.$i, 'entry_date' => now()->toDateString(), 'source_module' => 'load',
        'status' => 'posted', 'total_debit' => 100, 'total_credit' => 100,
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $invoices = [];
    for ($i = 0; $i < $count; $i++) {
        $invoices[] = \App\Models\Invoice::create([
            'invoice_number' => 'INV-W-'.$i, 'customer_id' => $customer->id,
            'subtotal' => 100, 'tax' => 0, 'discount' => 0, 'additional_charges' => 0, 'total' => 100,
            'paid_amount' => 0, 'due_amount' => 100, 'status' => \App\Models\Invoice::STATUS_CONFIRMED,
            'created_by' => $this->admin->id, 'currency' => 'SAR',
        ]);
    }
    $customer->updateBalance(100 * $count);

    $start = hrtime(true);
    foreach ($invoices as $invoice) {
        $recorder->record($invoice, 100, ['method' => 'cash', 'created_by' => $this->admin->id]);
    }
    $avg = (hrtime(true) - $start) / 1e6 / $count;
    fwrite(STDERR, sprintf("  load payment write avg %.1f ms over %d payments\n", $avg, $count));

    expect($avg)->toBeLessThan($budgetMs);
    expect((float) $customer->refresh()->balance)->toBe(0.0);
    expect((float) DB::table('invoices')->where('customer_id', $customer->id)->sum('due_amount'))->toBe(0.0);
    expect(DB::table('payments')->where('customer_id', $customer->id)->count())->toBe($count);

    expect(DB::table('journal_entry_headers')->where('posting_key', 'like', 'payment:%')->count())->toBe($count);

    $unbalanced = DB::table('journal_entry_lines')
        ->selectRaw('journal_entry_header_id')->groupBy('journal_entry_header_id')
        ->havingRaw('ROUND(SUM(debit) - SUM(credit), 2) != 0')->count();
    expect($unbalanced)->toBe(0);
})->group('load');

/**
 * Confirming orders at volume: each confirmation locks the order, reserves
 * stock, raises the invoice and posts it. Measures the average per order over
 * a sizeable existing ledger, then proves stock, receivables and the ledger
 * still agree. LOAD_CONFIRMS sets the count; LOAD_CONFIRM_BUDGET_MS the allowed
 * average per confirmation. Run on MySQL with DB_CONNECTION=mysql and a scratch
 * database (the suite refreshes it).
 */
test('confirming orders at volume stays fast and keeps stock and ledger consistent', function () {
    $count = (int) env('LOAD_CONFIRMS', 200);
    $budgetMs = (int) env('LOAD_CONFIRM_BUDGET_MS', 800);

    $warehouse = \App\Models\Warehouse::create([
        'name' => 'مستودع حجم', 'code' => 'WH-LOAD', 'location' => 'الرياض', 'status' => 'active',
        'is_active' => true, 'is_primary' => true, 'location_type' => \App\Models\Warehouse::TYPE_WAREHOUSE,
    ]);
    \App\Models\WarehouseInventory::create([
        'warehouse_id' => $warehouse->id, 'product_id' => $this->product->id,
        'quantity' => $count * 2, 'available_quantity' => $count * 2, 'reserved_quantity' => 0,
        'damaged_quantity' => 0, 'quarantined_quantity' => 0,
    ]);
    $customer = \App\Models\Customer::create(['name' => 'عميل تأكيد', 'phone' => '+966500008888', 'status' => 'نشط', 'balance' => 0]);

    seedInBulk('journal_entry_headers', (int) env('LOAD_JOURNALS', 5000), fn ($i) => [
        'entry_number' => 'JE-C-'.$i, 'entry_date' => now()->toDateString(), 'source_module' => 'load',
        'status' => 'posted', 'total_debit' => 100, 'total_credit' => 100,
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $orders = [];
    for ($i = 0; $i < $count; $i++) {
        $order = \App\Models\SalesOrder::create([
            'order_number' => 'SO-C-'.$i, 'customer_id' => $customer->id,
            'status' => \App\Models\SalesOrder::STATUS_PENDING, 'order_date' => now()->toDateString(),
            'subtotal' => 100, 'total' => 100, 'currency' => 'SAR',
            'fulfillment_warehouse_id' => $warehouse->id, 'created_by' => $this->admin->id,
        ]);
        $item = $order->items()->create(['product_id' => $this->product->id, 'quantity' => 1, 'unit_price' => 100]);
        $item->allocations()->create(['warehouse_id' => $warehouse->id, 'quantity' => 1]);
        $orders[] = $order;
    }

    $workflow = app(\App\Services\Sales\SalesOrderWorkflowService::class);
    $start = hrtime(true);
    foreach ($orders as $order) {
        $workflow->transitionTo($order->refresh(), \App\Models\SalesOrder::STATUS_CONFIRMED);
    }
    $avg = (hrtime(true) - $start) / 1e6 / $count;
    fwrite(STDERR, sprintf("  load confirm avg %.1f ms over %d orders\n", $avg, $count));

    expect($avg)->toBeLessThan($budgetMs);
    expect(\App\Models\SalesOrder::where('customer_id', $customer->id)->where('status', \App\Models\SalesOrder::STATUS_CONFIRMED)->count())->toBe($count);
    expect(\App\Models\Invoice::where('customer_id', $customer->id)->count())->toBe($count);
    expect((float) \App\Models\WarehouseInventory::where('warehouse_id', $warehouse->id)->sum('reserved_quantity'))->toBe((float) $count);
    expect((float) $customer->refresh()->balance)->toBe(100.0 * $count);

    $unbalanced = DB::table('journal_entry_lines')
        ->selectRaw('journal_entry_header_id')->groupBy('journal_entry_header_id')
        ->havingRaw('ROUND(SUM(debit) - SUM(credit), 2) != 0')->count();
    expect($unbalanced)->toBe(0);
})->group('load');

/**
 * Stock movements at volume: every adjustment writes a movement, moves the
 * warehouse balance, feeds or consumes FIFO layers and posts to the ledger.
 * Alternates stock-in and stock-out across products so the cost layers are
 * both created and consumed, over a sizeable existing movement table. Then
 * proves the product totals, warehouse balances and ledger still agree.
 * LOAD_MOVES sets the count; LOAD_MOVE_BUDGET_MS the allowed average per
 * movement.
 */
test('stock movements at volume stay fast and keep balances and ledger consistent', function () {
    $moves = (int) env('LOAD_MOVES', 400);
    $budgetMs = (int) env('LOAD_MOVE_BUDGET_MS', 500);

    $warehouse = \App\Models\Warehouse::create([
        'name' => 'مستودع حركات', 'code' => 'WH-MOVE', 'location' => 'الرياض', 'status' => 'active',
        'is_active' => true, 'is_primary' => true, 'location_type' => \App\Models\Warehouse::TYPE_WAREHOUSE,
    ]);
    $productIds = [];
    for ($p = 0; $p < 20; $p++) {
        $productIds[] = Product::create(['name_ar' => 'صنف حركة '.$p, 'sku' => 'SKU-MV-'.$p, 'price' => 10, 'cost_price' => 4])->id;
    }

    // Pre-existing history so the movement table is not measured empty.
    seedInBulk('stock_movements', (int) env('LOAD_MOVEMENTS', 20000), fn ($i) => [
        'product_id' => $this->product->id,
        'movement_type' => $i % 2 === 0 ? 'in' : 'out',
        'quantity' => 1 + $i % 20,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $before = DB::table('stock_movements')->count();

    $svc = app(\App\Services\Inventory\InventoryService::class);
    $start = hrtime(true);
    for ($i = 0; $i < $moves; $i++) {
        $pid = $productIds[$i % 20];
        // Two ins for every out, so a layer exists to consume and stock never runs dry.
        $qty = ($i % 3 === 2) ? -1 : 5;
        $svc->adjust($pid, $qty, $warehouse->id, ['reason' => 'load', 'unit_cost' => 4]);
    }
    $avg = (hrtime(true) - $start) / 1e6 / $moves;
    fwrite(STDERR, sprintf("  load stock movement avg %.1f ms over %d movements\n", $avg, $moves));

    expect($avg)->toBeLessThan($budgetMs);
    expect(DB::table('stock_movements')->count() - $before)->toBe($moves);

    // Product total equals the sum of its warehouse rows, and nothing went negative.
    foreach ($productIds as $pid) {
        $total = (float) DB::table('products')->where('id', $pid)->value('stock_quantity');
        $wh = (float) DB::table('warehouse_inventory')->where('product_id', $pid)->sum('quantity');
        expect($total)->toBe($wh)->and($wh)->toBeGreaterThanOrEqual(0.0);
    }

    $unbalanced = DB::table('journal_entry_lines')
        ->selectRaw('journal_entry_header_id')->groupBy('journal_entry_header_id')
        ->havingRaw('ROUND(SUM(debit) - SUM(credit), 2) != 0')->count();
    expect($unbalanced)->toBe(0);
})->group('load');
