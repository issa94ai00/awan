<?php

use App\Models\AuditLog;
use App\Models\Setting;
use App\Models\User;

/**
 * System parameters are audited: who changed which setting, from what, to what.
 * The observer sits on the model, so every writer is covered (settings screen,
 * currency and costing services) without each one remembering to log.
 */
function settingLogs(string $key): \Illuminate\Database\Eloquent\Collection
{
    // Migrations seed some settings, so scope to the key under test.
    return AuditLog::where('module', AuditLog::MODULE_SETTINGS)
        ->where('entity_type', 'setting')
        ->where('description', "Setting {$key}")
        ->orderBy('id')
        ->get();
}

test('creating a setting is logged with its value', function () {
    Setting::create(['key' => 'company_name', 'value' => 'Awaan']);

    $log = settingLogs('company_name')->sole();

    expect($log->action)->toBe(AuditLog::ACTION_CREATE)
        ->and($log->description)->toBe('Setting company_name')
        ->and($log->old_values['value'])->toBeNull()
        ->and($log->new_values['value'])->toBe('Awaan');
});

test('changing a value logs the old and new value and who did it', function () {
    $user = User::factory()->create();
    Setting::create(['key' => 'default_currency', 'value' => 'SYP']);
    AuditLog::query()->delete();

    $this->actingAs($user);
    Setting::set('default_currency', 'USD');

    $log = settingLogs('default_currency')->sole();

    expect($log->action)->toBe(AuditLog::ACTION_UPDATE)
        ->and($log->user_id)->toBe($user->id)
        ->and($log->old_values['value'])->toBe('SYP')
        ->and($log->new_values['value'])->toBe('USD');
});

test('saving the same value again does not log anything', function () {
    Setting::create(['key' => 'timezone', 'value' => 'Asia/Damascus']);
    AuditLog::query()->delete();

    Setting::set('timezone', 'Asia/Damascus');

    expect(settingLogs('timezone'))->toBeEmpty();
});

test('secret values are masked in the log', function () {
    Setting::create(['key' => 'smtp_password', 'value' => 'hunter2']);
    Setting::set('smtp_password', 'correct-horse');

    $logs = settingLogs('smtp_password');

    expect($logs)->toHaveCount(2);
    foreach ($logs as $log) {
        expect(json_encode([$log->old_values, $log->new_values]))
            ->not->toContain('hunter2')
            ->not->toContain('correct-horse');
    }
    expect($logs->last()->new_values['value'])->toBe('***');
});

test('deleting a setting is logged with the value it held', function () {
    $setting = Setting::create(['key' => 'footer_text', 'value' => 'bye']);
    AuditLog::query()->delete();

    $setting->delete();

    $log = settingLogs('footer_text')->sole();

    expect($log->action)->toBe(AuditLog::ACTION_DELETE)
        ->and($log->old_values['value'])->toBe('bye')
        ->and($log->new_values['value'])->toBeNull();
});

test('a failing audit write never blocks the setting from saving', function () {
    $this->mock(\App\Services\AuditService::class)
        ->shouldReceive('log')->andThrow(new RuntimeException('audit down'));

    Setting::create(['key' => 'resilient', 'value' => '1']);

    expect(Setting::get('resilient'))->toBe('1');
});
