<?php

use App\Models\Employee;
use App\Models\Setting;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;

/**
 * ERP-22: location pings are kept for a configured window and then deleted.
 * ErpGapsTest proves pruning removes a 40-day-old ping at the default; these
 * pin the parts a privacy promise rests on: recent pings survive, the
 * setting moves the cutoff, and a nonsense value cannot wipe everything.
 */
function pingEmployee(): Employee
{
    $w = Warehouse::create([
        'name' => 'فرع '.uniqid(), 'code' => 'W-'.uniqid(), 'location' => 'x', 'status' => 'active',
        'is_active' => true, 'is_primary' => false, 'location_type' => Warehouse::TYPE_BRANCH,
    ]);
    $user = User::factory()->create();

    return Employee::create([
        'name' => 'مندوب', 'email' => $user->email, 'phone' => '+9665'.random_int(10000000, 99999999),
        'position' => 'مندوب مبيعات', 'department' => 'المبيعات', 'hire_date' => now()->subYear()->toDateString(),
        'salary' => 4000, 'status' => 'نشط', 'user_id' => $user->id, 'warehouse_id' => $w->id,
    ]);
}

function pingAt(Employee $e, int $daysAgo): void
{
    DB::table('field_location_pings')->insert([
        'employee_id' => $e->id, 'latitude' => 34.7, 'longitude' => 36.7,
        'recorded_at' => now()->subDays($daysAgo),
    ]);
}

it('keeps pings inside the default 30-day window and drops older ones', function () {
    $e = pingEmployee();
    pingAt($e, 1);
    pingAt($e, 29);
    pingAt($e, 31);

    $this->artisan('field:prune-locations')->assertSuccessful();

    expect(DB::table('field_location_pings')->count())->toBe(2);
    expect(DB::table('field_location_pings')->where('recorded_at', '<', now()->subDays(30))->count())->toBe(0);
});

it('honours field_location_retention_days', function () {
    Setting::set('field_location_retention_days', 7);
    $e = pingEmployee();
    pingAt($e, 3);
    pingAt($e, 10);

    $this->artisan('field:prune-locations')->assertSuccessful();

    expect(DB::table('field_location_pings')->count())->toBe(1);
});

it('treats a zero or negative retention as one day, never as delete-everything-now', function () {
    Setting::set('field_location_retention_days', 0);
    $e = pingEmployee();
    pingAt($e, 0);
    pingAt($e, 5);

    $this->artisan('field:prune-locations')->assertSuccessful();

    expect(DB::table('field_location_pings')->count())->toBe(1);
});
