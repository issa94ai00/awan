<?php

namespace App\Http\Controllers\Api\Field;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Services\AuditService;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Manager approval of customers a rep opened in the field (ERP-20). A new
 * customer starts as `pending_approval`; no order or visit can use it until a
 * manager approves. Every decision is audited and the requester is notified.
 */
class FieldApprovalController extends Controller
{
    public function pending(): JsonResponse
    {
        $rows = Customer::where('approval_status', 'pending_approval')
            ->with('employee:id,name')->latest('id')->get();

        return response()->json(['success' => true, 'data' => $rows]);
    }

    public function approve(Request $request, Customer $customer): JsonResponse
    {
        return $this->decide($request, $customer, 'approved');
    }

    public function reject(Request $request, Customer $customer): JsonResponse
    {
        $request->validate(['note' => 'required|string|max:500']);

        return $this->decide($request, $customer, 'rejected');
    }

    private function decide(Request $request, Customer $customer, string $decision): JsonResponse
    {
        if ($customer->approval_status !== 'pending_approval') {
            return response()->json(['success' => false, 'message' => 'هذا العميل ليس بانتظار الموافقة.', 'data' => null], 422);
        }

        $note = $request->input('note');
        $customer->update([
            'approval_status' => $decision,
            'approval_decided_by' => $request->user()->id,
            'approval_decided_at' => now(),
            'approval_note' => $note,
        ]);

        app(AuditService::class)->log(
            'customer_approval_'.$decision, 'customer', $customer->id,
            sprintf('%s العميل %s', $decision === 'approved' ? 'تمت الموافقة على' : 'رُفض', $customer->name),
            ['approval_status' => 'pending_approval'], ['approval_status' => $decision, 'note' => $note], 'crm'
        );

        if ($customer->approval_requested_by) {
            app(NotificationService::class)->sendToUser(
                $customer->approval_requested_by,
                $decision === 'approved' ? 'تمت الموافقة على عميلك' : 'رُفض طلب عميلك',
                sprintf('العميل %s: %s', $customer->name, $decision === 'approved' ? 'يمكنك الآن البيع له.' : ($note ?: 'تم الرفض.')),
                $decision === 'approved' ? 'success' : 'warning',
                ['customer_id' => $customer->id]
            );
        }

        return response()->json(['success' => true, 'data' => $customer->fresh()]);
    }
}
