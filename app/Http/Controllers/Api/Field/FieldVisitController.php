<?php

namespace App\Http\Controllers\Api\Field;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\FieldRoute;
use App\Models\FieldVisit;
use App\Models\Setting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * Visit schedules and routes (ERP-19): the day's plan, arrival with location,
 * departure with an outcome, and photos. A rep works their own visits; a
 * manager plans for any rep and sees them all.
 */
class FieldVisitController extends Controller
{
    private function employeeId(Request $request): ?int
    {
        return $request->user()->employee?->id;
    }

    private function scoped(Request $request)
    {
        $query = FieldVisit::query();

        return $request->user()->isSalesScoped()
            ? $query->where('employee_id', (int) $this->employeeId($request))
            : $query;
    }

    private function find(Request $request, int $id): FieldVisit
    {
        return $this->scoped($request)->findOrFail($id);
    }

    public function index(Request $request): JsonResponse
    {
        $query = $this->scoped($request)->with(['customer:id,name,phone,latitude,longitude', 'route:id,name', 'photos'])
            ->orderBy('planned_date')->orderBy('sequence');

        $query->whereDate('planned_date', $request->input('date', now()->toDateString()));

        if ($request->filled('employee_id') && ! $request->user()->isSalesScoped()) {
            $query->where('employee_id', (int) $request->employee_id);
        }
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        return response()->json(['success' => true, 'data' => $query->get()]);
    }

    /**
     * The office's view of visits: a date range across every rep (or one), with
     * the arrival details a manager checks — time, distance from the customer's
     * saved location, battery at check-in and outcome. Read-only and outside the
     * field app gate, so the web dashboard needs no app-version header.
     */
    public function adminIndex(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => 'nullable|date',
            'to' => 'nullable|date|after_or_equal:from',
            'employee_id' => 'nullable|integer|exists:employees,id',
            'status' => 'nullable|in:'.implode(',', [FieldVisit::STATUS_PLANNED, FieldVisit::STATUS_IN_PROGRESS, FieldVisit::STATUS_COMPLETED, FieldVisit::STATUS_SKIPPED]),
            'low_battery' => 'nullable|boolean',
            'per_page' => 'nullable|integer|min:1|max:200',
        ]);

        $from = $data['from'] ?? now()->toDateString();
        $to = $data['to'] ?? $from;

        $page = FieldVisit::query()
            ->with(['customer:id,name,phone,latitude,longitude', 'employee:id,name'])
            ->whereDate('planned_date', '>=', $from)->whereDate('planned_date', '<=', $to)
            ->when($data['employee_id'] ?? null, fn ($q, $id) => $q->where('employee_id', $id))
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($request->boolean('low_battery'), fn ($q) => $q->where('battery_at_check_in', '<=', 20))
            ->orderByDesc('planned_date')->orderBy('employee_id')->orderBy('sequence')
            ->paginate((int) ($data['per_page'] ?? 50));

        $page->getCollection()->transform(function (FieldVisit $v) {
            $c = $v->customer;
            $distance = ($v->check_in_lat !== null && $c?->latitude !== null && $c?->longitude !== null)
                ? (int) round(self::distanceMetres((float) $v->check_in_lat, (float) $v->check_in_lng, (float) $c->latitude, (float) $c->longitude))
                : null;

            return [
                'id' => $v->id,
                'planned_date' => $v->planned_date?->toDateString(),
                'status' => $v->status,
                'employee' => $v->employee?->only(['id', 'name']),
                'customer' => $c?->only(['id', 'name', 'phone']),
                'check_in_at' => $v->check_in_at,
                'check_out_at' => $v->check_out_at,
                'duration_minutes' => ($v->check_in_at && $v->check_out_at) ? (int) $v->check_in_at->diffInMinutes($v->check_out_at) : null,
                'distance_at_check_in_m' => $v->distance_m ?? $distance,
                'is_remote_checkin' => (bool) $v->is_remote_checkin,
                'battery_at_check_in' => $v->battery_at_check_in,
                'outcome' => $v->outcome,
            ];
        });

        return response()->json(['success' => true, 'data' => $page]);
    }

    /** Plans a visit; reps plan for themselves, managers for any rep. */
    public function store(Request $request): JsonResponse
    {
        $scoped = $request->user()->isSalesScoped();
        $data = $request->validate([
            'employee_id' => [$scoped ? 'nullable' : 'required', 'integer', 'exists:employees,id'],
            'customer_id' => 'required|integer|exists:customers,id',
            'route_id' => 'nullable|integer|exists:field_routes,id',
            'planned_date' => 'required|date',
            'sequence' => 'nullable|integer|min:0',
        ]);

        $employeeId = $scoped ? $this->employeeId($request) : (int) $data['employee_id'];
        if (! $employeeId) {
            return $this->fail('حسابك غير مرتبط بموظف.', 403);
        }
        if ($scoped && ! $request->user()->servesCustomer((int) $data['customer_id'])) {
            return $this->fail('هذا العميل غير مسند إليك', 403);
        }
        if (Customer::whereKey($data['customer_id'])->value('approval_status') === 'pending_approval') {
            return $this->fail('العميل بانتظار موافقة المدير ولا يمكن جدولة زيارته بعد.', 422);
        }

        $visit = FieldVisit::create([
            'employee_id' => $employeeId,
            'customer_id' => $data['customer_id'],
            'route_id' => $data['route_id'] ?? null,
            'planned_date' => $data['planned_date'],
            'sequence' => $data['sequence'] ?? 0,
            'status' => FieldVisit::STATUS_PLANNED,
            'created_by' => $request->user()->id,
        ]);

        return response()->json(['success' => true, 'data' => $visit->load('customer:id,name')], 201);
    }

    /** Arrival: stamps the place and both clocks. */
    public function checkIn(Request $request, int $visit): JsonResponse
    {
        $v = $this->find($request, $visit);
        $data = $request->validate([
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
            'accuracy' => 'nullable|numeric|min:0',
            'battery_level' => 'nullable|integer|between:0,100',
        ]);

        if ($v->status !== FieldVisit::STATUS_PLANNED) {
            return $this->fail('الزيارة بدأت أو انتهت بالفعل.', 422);
        }

        // Arrival check (`field_arrival_radius_m`, 0 = off). The distance is always
        // recorded when the customer has a saved location. Beyond the radius the
        // check-in is refused in strict mode (`field_arrival_strict`, default on)
        // and otherwise accepted and flagged as a remote arrival (FV-02).
        $radius = (int) Setting::get('field_arrival_radius_m', 0);
        $customer = $v->customer;
        $metres = null;
        $remote = false;
        if ($customer && $customer->latitude !== null && $customer->longitude !== null) {
            $metres = (int) round(self::distanceMetres((float) $data['latitude'], (float) $data['longitude'], (float) $customer->latitude, (float) $customer->longitude));
            if ($radius > 0 && $metres > $radius) {
                if ((bool) Setting::get('field_arrival_strict', true)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'أنت بعيد عن موقع العميل. اقترب ضمن '.$radius.' متر لتسجيل الوصول.',
                        'data' => ['reason' => 'too_far', 'distance_m' => $metres, 'radius_m' => $radius],
                    ], 422);
                }
                $remote = true;
            }
        }

        $v->update([
            'status' => FieldVisit::STATUS_IN_PROGRESS,
            'check_in_at' => now(),
            'device_check_in_at' => $request->attributes->get('device_time'),
            'check_in_lat' => $data['latitude'],
            'check_in_lng' => $data['longitude'],
            'check_in_accuracy' => $data['accuracy'] ?? null,
            'battery_at_check_in' => $data['battery_level'] ?? null,
            'distance_m' => $metres,
            'is_remote_checkin' => $remote,
        ]);

        return response()->json(['success' => true, 'data' => $v->fresh()]);
    }

    /** Great-circle distance between two coordinates, in metres. */
    public static function distanceMetres(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $r = 6371000;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2 * $r * asin(min(1, sqrt($a)));
    }

    /** Departure with the visit's outcome. */
    public function checkOut(Request $request, int $visit): JsonResponse
    {
        $v = $this->find($request, $visit);
        $data = $request->validate([
            'outcome' => 'required|in:'.implode(',', FieldVisit::OUTCOMES),
            'outcome_notes' => 'nullable|string|max:2000',
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180|required_with:latitude',
        ]);

        if ($v->status !== FieldVisit::STATUS_IN_PROGRESS) {
            return $this->fail('سجّل الوصول أولاً قبل المغادرة.', 422);
        }

        $v->update([
            'status' => FieldVisit::STATUS_COMPLETED,
            'check_out_at' => now(),
            'device_check_out_at' => $request->attributes->get('device_time'),
            'check_out_lat' => $data['latitude'] ?? null,
            'check_out_lng' => $data['longitude'] ?? null,
            'outcome' => $data['outcome'],
            'outcome_notes' => $data['outcome_notes'] ?? null,
        ]);

        return response()->json(['success' => true, 'data' => $v->fresh()]);
    }

    public function skip(Request $request, int $visit): JsonResponse
    {
        $v = $this->find($request, $visit);
        $data = $request->validate(['outcome_notes' => 'required|string|max:2000']);

        if ($v->status !== FieldVisit::STATUS_PLANNED) {
            return $this->fail('لا يمكن تخطي زيارة بدأت أو انتهت.', 422);
        }

        $v->update(['status' => FieldVisit::STATUS_SKIPPED, 'outcome_notes' => $data['outcome_notes']]);

        return response()->json(['success' => true, 'data' => $v->fresh()]);
    }

    public function addPhoto(Request $request, int $visit): JsonResponse
    {
        $v = $this->find($request, $visit);
        $request->validate(['photo' => 'required|image|max:8192', 'caption' => 'nullable|string|max:255']);

        $path = $request->file('photo')->store('field/visits/'.$v->id, 'public');
        $photo = $v->photos()->create([
            'path' => $path,
            'caption' => $request->input('caption'),
            'taken_at' => $request->attributes->get('device_time') ?? now(),
        ]);

        return response()->json(['success' => true, 'data' => array_merge($photo->toArray(), ['url' => Storage::disk('public')->url($path)])], 201);
    }

    // ---- Routes (manager plans, rep reads) ----

    public function routes(Request $request): JsonResponse
    {
        $query = FieldRoute::with('employee:id,name')->withCount('visits');
        if ($request->user()->isSalesScoped()) {
            $query->where('employee_id', (int) $this->employeeId($request));
        }

        return response()->json(['success' => true, 'data' => $query->orderBy('name')->get()]);
    }

    public function storeRoute(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'employee_id' => 'required|integer|exists:employees,id',
            'weekday' => 'nullable|integer|between:0,6',
        ]);

        return response()->json(['success' => true, 'data' => FieldRoute::create($data)], 201);
    }

    private function fail(string $message, int $status): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message, 'data' => null], $status);
    }
}
