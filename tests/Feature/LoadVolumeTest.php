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
 *   LOAD_INVOICES=50000 LOAD_MOVEMENTS=100000 LOAD_BUDGET_MS=3000 \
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

    seedInBulk('invoices', $invoices, function ($i) {
        $at = now()->subDays($i % 365)->toDateTimeString();

        return [
            'invoice_number' => 'LOAD-'.$i,
            'subtotal' => 100, 'tax' => 0, 'discount' => 0, 'total' => 100,
            'status' => $i % 3 === 0 ? 'paid' : 'pending',
            'created_at' => $at, 'updated_at' => $at,
        ];
    });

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

    $slow = [];
    foreach ([
        '/api/v1/invoices',
        '/api/v1/invoices?status=paid',
        '/api/v1/admin/inventory/movements',
        '/api/v1/admin/reports/sales/summary',
        '/api/v1/analytics/kpis',
    ] as $url) {
        [$response, $ms] = timedGet($this, $url);
        expect($response->status())->toBeLessThan(500, "$url returned ".$response->status());
        fwrite(STDERR, sprintf("  load %-45s %5d ms (HTTP %d)\n", $url, $ms, $response->status()));
        if ($ms > $budgetMs) {
            $slow[] = sprintf('%s took %d ms (budget %d)', $url, $ms, $budgetMs);
        }
    }

    expect($slow)->toBe([], implode('; ', $slow));
})->group('load');
