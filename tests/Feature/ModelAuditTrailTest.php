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
