<?php

use App\Models\Invoice;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Services\FinancialAnalyticsService;

/**
 * Receivables, payables and aging count what is still owed: the balance after
 * payments and credit notes, skipping cancelled documents. A not-yet-due
 * invoice is current, not missing.
 */
function arInvoice(array $attrs): Invoice
{
    return Invoice::create(array_merge([
        'invoice_number' => 'INV-AR-'.uniqid(), 'status' => 'sent',
        'subtotal' => 100, 'tax' => 0, 'total' => 100, 'due_amount' => 100,
    ], $attrs));
}

beforeEach(function () {
    $this->svc = app(FinancialAnalyticsService::class);
    $this->supplier = Supplier::create(['name' => 'مورد', 'status' => 'active', 'balance' => 0]);
});

test('receivables count the unpaid balance, not the invoice total', function () {
    arInvoice(['total' => 100, 'paid_amount' => 40, 'due_date' => now()->addDays(5)->toDateString()]);

    expect($this->svc->getFinancialSummary(now()->subYear()->toDateString(), now()->toDateString())['accounts_receivable'])
        ->toEqual(60.0);
});

test('a paid invoice and a cancelled invoice are not receivables', function () {
    arInvoice(['total' => 100, 'paid_amount' => 100, 'due_date' => now()->addDays(5)->toDateString()]);
    arInvoice(['total' => 100, 'status' => Invoice::STATUS_CANCELLED, 'due_date' => now()->addDays(5)->toDateString()]);

    expect($this->svc->getFinancialSummary(now()->subYear()->toDateString(), now()->toDateString())['accounts_receivable'])
        ->toEqual(0.0);
});

test('aging puts a not-yet-due invoice in current and an overdue one in its bucket', function () {
    arInvoice(['total' => 100, 'due_date' => now()->addDays(10)->toDateString()]);
    arInvoice(['total' => 50, 'due_date' => now()->subDays(45)->toDateString()]);

    $aging = $this->svc->getAccountsAging(now()->toDateString());

    expect($aging['current'])->toEqual(100.0)
        ->and($aging['31_60_days'])->toEqual(50.0)
        ->and($aging['1_30_days'])->toEqual(0.0);
});

test('payables count the unpaid balance of open purchase orders', function () {
    PurchaseOrder::create([
        'order_number' => 'PO-'.uniqid(), 'supplier_id' => $this->supplier->id, 'status' => PurchaseOrder::STATUS_CONFIRMED,
        'total' => 300, 'paid_amount' => 120, 'order_date' => now()->toDateString(),
        'due_date' => now()->addDays(3)->toDateString(),
    ]);
    PurchaseOrder::create([
        'order_number' => 'PO-'.uniqid(), 'supplier_id' => $this->supplier->id, 'status' => PurchaseOrder::STATUS_CANCELLED,
        'total' => 999, 'paid_amount' => 0, 'order_date' => now()->toDateString(),
        'due_date' => now()->addDays(3)->toDateString(),
    ]);

    expect($this->svc->getFinancialSummary(now()->subYear()->toDateString(), now()->toDateString())['accounts_payable'])
        ->toEqual(180.0);
});
