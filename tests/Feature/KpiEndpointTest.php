<?php

use App\Models\User;

it('returns all nine management KPIs', function () {
    $this->actingAs(User::factory()->admin()->create())
        ->getJson('/api/v1/analytics/kpis')
        ->assertOk()
        ->assertJsonStructure(['period_days', 'generated_at', 'kpis' => [
            'inventory_accuracy', 'dso', 'order_to_invoice_hours', 'stockout_rate',
            'dead_stock_value', 'gross_margin', 'clean_posting_rate',
            'duplicate_field_orders', 'field_order_to_invoice_hours',
        ]]);
});

it('breaks gross margin down by product and branch', function () {
    $this->actingAs(User::factory()->admin()->create())
        ->getJson('/api/v1/analytics/kpis')
        ->assertOk()
        ->assertJsonStructure(['kpis' => ['gross_margin' => ['value', 'by_product', 'by_branch']]]);
});

it('rejects an out-of-range window', function () {
    $this->actingAs(User::factory()->admin()->create())
        ->getJson('/api/v1/analytics/kpis?days=1')
        ->assertStatus(422);
});

it('counts a repeated field order as one duplicate', function () {
    $customer = \App\Models\Customer::create(['name' => 'عميل', 'email' => 'kpi@example.test', 'status' => 'active']);
    $row = ['customer_id' => $customer->id, 'device_created_at' => now()->subHour(), 'total' => 100,
        'status' => 'pending', 'order_date' => now(), 'created_at' => now(), 'updated_at' => now()];
    \Illuminate\Support\Facades\DB::table('sales_orders')->insert([
        $row + ['order_number' => 'KPI-1'], $row + ['order_number' => 'KPI-2'],
    ]);

    $this->actingAs(User::factory()->admin()->create())
        ->getJson('/api/v1/analytics/kpis')
        ->assertOk()
        ->assertJsonPath('kpis.duplicate_field_orders.value', 1);
});
