<?php

namespace App\Http\Controllers\Api\Field;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\FieldLocationPing;
use App\Models\FieldVisit;
use App\Models\SalesOrder;
use App\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Team screen and remote sign-out for managers (ERP-23). */
class FieldTeamController extends Controller
{
    public function index(): JsonResponse
    {
        $today = now()->toDateString();

        $rows = Employee::whereNotNull('user_id')->with('user:id,name')->get()->map(function (Employee $e) use ($today) {
            $last = FieldLocationPing::where('employee_id', $e->id)->latest('recorded_at')->first();
            $visits = FieldVisit::where('employee_id', $e->id)->whereDate('planned_date', $today)->get();

            return [
                'employee_id' => $e->id,
                'name' => $e->name,
                'user_id' => $e->user_id,
                'active_sessions' => $e->user?->tokens()->count() ?? 0,
                'last_location' => $last ? ['latitude' => $last->latitude, 'longitude' => $last->longitude, 'at' => $last->recorded_at] : null,
                'visits_planned' => $visits->count(),
                'visits_completed' => $visits->where('status', FieldVisit::STATUS_COMPLETED)->count(),
                'orders_today' => SalesOrder::where('assigned_employee_id', $e->id)->whereDate('created_at', $today)->count(),
            ];
        });

        return response()->json(['success' => true, 'data' => $rows->filter(fn ($r) => $r['active_sessions'] > 0 || $r['visits_planned'] > 0)->values()]);
    }

    /** Signs the employee's phone out: every token is deleted, so its next call is a 401. */
    public function revokeSessions(Request $request, int $employee): JsonResponse
    {
        $e = Employee::with('user')->findOrFail($employee);
        if (! $e->user) {
            return response()->json(['success' => false, 'message' => 'الموظف بلا حساب.', 'data' => null], 422);
        }

        // Remember which tokens were revoked so the phone is told "session revoked"
        // (and can wipe its local data) instead of a plain 401.
        $now = now();
        $e->user->tokens()->pluck('id')->each(fn ($id) => DB::table('revoked_sessions')->insertOrIgnore([
            'token_id' => $id, 'user_id' => $e->user->id, 'revoked_at' => $now,
        ]));
        $count = $e->user->tokens()->delete();

        app(AuditService::class)->log('field_sessions_revoked', 'employee', $e->id, 'إبطال جلسات الهاتف للموظف '.$e->name, null, ['revoked' => $count], 'field');

        return response()->json(['success' => true, 'data' => ['revoked' => $count]]);
    }
}
