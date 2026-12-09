<?php

use App\Models\AccountingPeriod;
use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\User;

/**
 * ERP study §7: every sensitive action leaves an audit line. Financial models
 * carry the Auditable trait, so the line is written however the change arrives.
 */
it('audits an invoice being created, changed and deleted, with old and new values', function () {
    $this->actingAs(User::factory()->create(['is_admin' => true]));

    $invoice = Invoice::create(['invoice_number' => 'AUD-1', 'total' => 100, 'status' => 'pending']);
    $invoice->update(['status' => 'paid']);
    $invoice->delete();

    $logs = AuditLog::where('entity_type', 'invoice')->where('entity_id', $invoice->id)->orderBy('id')->get();

    expect($logs->pluck('action')->all())->toBe(['create', 'update', 'delete']);
    expect($logs[1]->old_values['status'])->toBe('pending');
    expect($logs[1]->new_values['status'])->toBe('paid');
    expect($logs[1]->user_id)->not->toBeNull();
});

it('does not log an update that changed nothing', function () {
    $invoice = Invoice::create(['invoice_number' => 'AUD-2', 'total' => 50, 'status' => 'pending']);
    AuditLog::query()->delete();

    $invoice->update(['status' => 'pending']);
    $invoice->touch();

    expect(AuditLog::count())->toBe(0);
});

it('audits closing and reopening an accounting period', function () {
    $period = AccountingPeriod::create([
        'name' => 'AUD', 'start_date' => '2026-01-01', 'end_date' => '2026-01-31', 'status' => AccountingPeriod::STATUS_OPEN,
    ]);
    $period->update(['status' => AccountingPeriod::STATUS_CLOSED]);
    $period->update(['status' => AccountingPeriod::STATUS_OPEN]);

    $updates = AuditLog::where('entity_type', 'accountingperiod')->where('action', 'update')->get();

    expect($updates)->toHaveCount(2);
    expect($updates[0]->new_values['status'])->toBe(AccountingPeriod::STATUS_CLOSED);
});

it('audits a product price change but not a stock counter change', function () {
    $product = \App\Models\Product::create(['name_ar' => 'صنف تدقيق', 'sku' => 'AUD-P', 'price' => 10, 'cost_price' => 4]);
    AuditLog::query()->delete();

    $product->update(['stock_quantity' => 7, 'in_stock' => true]);
    expect(AuditLog::count())->toBe(0);

    $product->update(['price' => 12]);
    $log = AuditLog::where('entity_type', 'product')->where('action', 'update')->first();

    expect($log)->not->toBeNull();
    expect((float) $log->old_values['price'])->toBe(10.0);
    expect((float) $log->new_values['price'])->toBe(12.0);
    expect($log->module)->toBe(AuditLog::MODULE_PRODUCTS);
    expect($log->new_values)->not->toHaveKey('stock_quantity');
});

it('audits a customer credit-limit change but not balance movement or credentials', function () {
    $customer = \App\Models\Customer::create(['name' => 'عميل تدقيق', 'phone' => '0999000111', 'credit_limit' => 1000]);
    AuditLog::query()->delete();

    $customer->update(['balance' => 250, 'total_purchases' => 250]);
    expect(AuditLog::count())->toBe(0);

    $customer->update(['credit_limit' => 5000]);
    $log = AuditLog::where('entity_type', 'customer')->where('action', 'update')->first();

    expect($log)->not->toBeNull();
    expect((float) $log->old_values['credit_limit'])->toBe(1000.0);
    expect((float) $log->new_values['credit_limit'])->toBe(5000.0);
    expect($log->module)->toBe(AuditLog::MODULE_CUSTOMERS);
});

it('audits a supplier credit-limit change but not balance movement', function () {
    $supplier = \App\Models\Supplier::create(['name' => 'مورد تدقيق', 'credit_limit' => 2000]);
    AuditLog::query()->delete();

    $supplier->update(['balance' => 300]);
    expect(AuditLog::count())->toBe(0);

    $supplier->update(['credit_limit' => 4000]);
    $log = AuditLog::where('entity_type', 'supplier')->where('action', 'update')->first();

    expect((float) $log->new_values['credit_limit'])->toBe(4000.0);
    expect($log->module)->toBe(AuditLog::MODULE_SUPPLIERS);
});
