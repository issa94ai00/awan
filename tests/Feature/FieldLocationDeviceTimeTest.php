<?php

use App\Models\Employee;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;

/**
 * ERP-22 regression: the app sends device timestamps in UTC ("...Z"), which
 * MySQL refused, so every such ping was lost. They must now be stored.
 */
it('stores location pings whose device time is ISO-8601 UTC', function () {
    $w = Warehouse::create([
        'name' => 'فرع '.uniqid(), 'code' => 'W-'.uniqid(), 'location' => 'x', 'status' => 'active',
        'is_active' => true, 'is_primary' => false, 'location_type' => Warehouse::TYPE_BRANCH,
    ]);
    $user = User::factory()->create();
    $employee = Employee::create([
        'name' => 'مندوب', 'email' => $user->email, 'phone' => '+9665'.random_int(10000000, 99999999),
        'position' => 'مندوب', 'department' => 'المبيعات', 'hire_date' => now()->subYear()->toDateString(),
        'salary' => 3000, 'status' => 'نشط', 'user_id' => $user->id, 'warehouse_id' => $w->id,
        'location_consent_at' => now(),
    ]);

    $this->actingAs($user, 'sanctum')->postJson('/api/v1/field/location', [
        'points' => [
            ['latitude' => 33.5, 'longitude' => 36.3, 'accuracy' => 5, 'recorded_at' => '2026-12-14T12:29:13Z'],
        ],
    ])->assertCreated();

    $stored = DB::table('field_location_pings')->where('employee_id', $employee->id)->value('device_recorded_at');

    // MySQL accepts only the local format; the stored value must be in it.
    expect($stored)->toMatch('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/');
    expect(\Carbon\Carbon::createFromFormat('Y-m-d H:i:s', $stored, config('app.timezone'))->utc()->toIso8601String())->toBe('2026-12-14T12:29:13+00:00');
});
