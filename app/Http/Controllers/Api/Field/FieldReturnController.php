<?php

namespace App\Http\Controllers\Api\Field;

use App\Http\Controllers\Controller;
use App\Models\FieldReturnRequest;
use App\Models\Invoice;
use App\Services\AuditService;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Returns logged from the field become a request the accountant reviews
 * (ERP-21); the field app never posts a credit note itself.
 */
class FieldReturnController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = FieldReturnRequest::with(['customer:id,name', 'employee:id,name', 'invoice:id,invoice_number'])->latest('id');
        if ($request->user()->isSalesScoped()) {
            $query->where('employee_id', (int) $request->user()->employee?->id);
        }
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        return response()->json(['success' => true, 'data' => $query->paginate(min((int) $request->input('per_page', 20) ?: 20, 100))]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'customer_id' => 'required|integer|exists:customers,id',
            'invoice_id' => 'nullable|integer|exists:invoices,id',
            'reason' => 'nullable|string|max:500',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.quantity' => 'required|numeric|min:0.001',
            'items.*.note' => 'nullable|string|max:255',
        ]);

        $user = $request->user();
        if (! $user->servesCustomer((int) $data['customer_id'])) {
            return response()->json(['success' => false, 'message' => 'هذا العميل غير مسند إليك', 'data' => null], 403);
        }
        if (! empty($data['invoice_id']) && Invoice::whereKey($data['invoice_id'])->value('customer_id') != $data['customer_id']) {
            return response()->json(['success' => false, 'message' => 'الفاتورة لا تخص هذا العميل.', 'data' => null], 422);
        }
        if (! $user->employee) {
            return response()->json(['success' => false, 'message' => 'حسابك غير مرتبط بموظف.', 'data' => null], 403);
        }

        $return = FieldReturnRequest::create($data + [
            'request_number' => 'FRR-'.str_pad((string) (((int) FieldReturnRequest::max('id')) + 1), 6, '0', STR_PAD_LEFT),
            'employee_id' => $user->employee->id,
            'status' => FieldReturnRequest::STATUS_PENDING,
            'device_created_at' => $request->attributes->get('device_time'),
        ]);

        app(NotificationService::class)->sendToUsers(
            array_unique(array_merge(
                app(NotificationService::class)->adminIds(),
                \App\Models\User::whereHas('roles', fn ($q) => $q->where('name', 'accountant'))->pluck('id')->all()
            )),
            'طلب مرتجع ميداني جديد',
            sprintf('الطلب %s بانتظار مراجعة المحاسب.', $return->request_number),
            'info',
            ['field_return_request_id' => $return->id]
        );

        return response()->json(['success' => true, 'data' => $return], 201);
    }

    public function approve(Request $request, FieldReturnRequest $returnRequest): JsonResponse
    {
        return $this->decide($request, $returnRequest, FieldReturnRequest::STATUS_APPROVED);
    }

    public function reject(Request $request, FieldReturnRequest $returnRequest): JsonResponse
    {
        $request->validate(['note' => 'required|string|max:500']);

        return $this->decide($request, $returnRequest, FieldReturnRequest::STATUS_REJECTED);
    }

    /** Marks the decision; the credit note itself is raised from the RMA/credit-note screens. */
    private function decide(Request $request, FieldReturnRequest $r, string $status): JsonResponse
    {
        if ($r->status !== FieldReturnRequest::STATUS_PENDING) {
            return response()->json(['success' => false, 'message' => 'تم البت في هذا الطلب مسبقاً.', 'data' => null], 422);
        }

        $r->update([
            'status' => $status,
            'decided_by' => $request->user()->id,
            'decided_at' => now(),
            'decision_note' => $request->input('note'),
        ]);

        app(AuditService::class)->log('field_return_'.$status, 'field_return_request', $r->id, 'قرار على طلب مرتجع ميداني '.$r->request_number, null, ['status' => $status], 'sales');

        return response()->json(['success' => true, 'data' => $r->fresh()]);
    }
}
