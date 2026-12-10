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
