<?php

namespace App\Http\Controllers\Api\Field;

use App\Http\Controllers\Controller;
use App\Models\FieldLocationPing;
use App\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * The location trail (ERP-22): stored only after the employee has consented,
 * kept for `field_location_retention_days` (default 30) and then deleted by
 * `field:prune-locations`.
 */
class FieldLocationController extends Controller
{
    public function consent(Request $request): JsonResponse
    {
        $request->validate(['granted' => 'required|boolean']);
        $employee = $request->user()->employee;
        if (! $employee) {
            return response()->json(['success' => false, 'message' => 'حسابك غير مرتبط بموظف.', 'data' => null], 403);
        }

        $granted = $request->boolean('granted');
        $employee->forceFill(['location_consent_at' => $granted ? now() : null])->save();

        app(AuditService::class)->log($granted ? 'location_consent_granted' : 'location_consent_revoked', 'employee', $employee->id, 'إذن تتبع الموقع', null, ['granted' => $granted], 'field');

        return response()->json(['success' => true, 'data' => ['tracking' => $granted]]);
    }

    /** Accepts a batch (the app buffers offline); drops everything without consent. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'points' => 'required|array|min:1|max:500',
            'points.*.latitude' => 'required|numeric|between:-90,90',
            'points.*.longitude' => 'required|numeric|between:-180,180',
            'points.*.accuracy' => 'nullable|numeric|min:0',
            'points.*.recorded_at' => 'nullable|date',
        ]);

        $employee = $request->user()->employee;
        if (! $employee || ! $employee->location_consent_at) {
            return response()->json(['success' => false, 'message' => 'لم تمنح إذن تتبع الموقع.', 'data' => null], 403);
        }

        $now = now();
        FieldLocationPing::insert(collect($data['points'])->map(function ($p) use ($employee, $now, $request) {
            // The app sends ISO-8601 in UTC ("...Z"); MySQL only takes the local
            // format, so convert to the app timezone before storing.
            $deviceAt = isset($p['recorded_at'])
                ? Carbon::parse($p['recorded_at'])->setTimezone(config('app.timezone'))
                : $request->attributes->get('device_time');

            return [
                'employee_id' => $employee->id,
                'latitude' => $p['latitude'],
                'longitude' => $p['longitude'],
                'accuracy' => $p['accuracy'] ?? null,
                'recorded_at' => $now,
                'device_recorded_at' => $deviceAt?->format('Y-m-d H:i:s'),
            ];
        })->all());

        return response()->json(['success' => true, 'data' => ['stored' => count($data['points'])]], 201);
    }

    /** A manager reads one rep's trail for a day. */
    public function trail(Request $request, int $employee): JsonResponse
    {
        $day = $request->input('date', now()->toDateString());
        $points = FieldLocationPing::where('employee_id', $employee)->whereDate('recorded_at', $day)->orderBy('recorded_at')->get();

        return response()->json(['success' => true, 'data' => $points]);
    }
}
