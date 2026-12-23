<?php

namespace App\Http\Controllers\Api\Field;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\DeliveryProof;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\SalesOrder;
use App\Services\Sales\PaymentRecorder;
use App\Services\Sales\SalesOrderWorkflowService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Collector and driver duties (ERP-25): collecting against open invoices
 * (permission `field.collect`) and proving delivery with a signature and photo
 * (permission `field.deliver`). Money goes through the same PaymentRecorder the
 * office uses; delivery goes through the order workflow.
 */
class FieldCollectionController extends Controller
{
    public function outstanding(Request $request): JsonResponse
    {
        $request->validate(['customer_id' => 'nullable|integer|exists:customers,id']);

        $rows = Invoice::with('customer:id,name,phone')
            ->whereNotIn('status', [Invoice::STATUS_CANCELLED])
            ->when($request->filled('customer_id'), fn ($q) => $q->where('customer_id', $request->customer_id))
            ->when($this->isRepScoped($request->user()), fn ($q) => $q->whereIn('customer_id', $this->servedCustomerIds($request->user())))
            ->orderBy('due_date')->limit(200)->get()
            ->filter(fn (Invoice $i) => $i->outstanding() > 0.009)
            ->map(fn (Invoice $i) => [
                'invoice_id' => $i->id,
                'invoice_number' => $i->invoice_number,
                'customer' => $i->customer?->only(['id', 'name', 'phone']),
                'total' => (float) $i->total,
                'outstanding' => round($i->outstanding(), 5),
                'due_date' => $i->due_date,
            ])->values();

        return response()->json(['success' => true, 'data' => $rows]);
    }

    /**
     * The customer's standing, for the collector about to take a payment:
     * balance, credit limit, what is still unpaid and the last payment.
     * Read-only, behind the same `field.collect` permission as collecting.
     */
    public function account(Request $request, Customer $customer): JsonResponse
    {
        if (! $request->user()->servesCustomer($customer->id) && $this->isRepScoped($request->user())) {
            return response()->json([
                'success' => false,
                'message' => 'هذا العميل غير مسند إليك.',
                'data' => null,
            ], 403);
        }

        $open = $customer->invoices()
            ->whereNotIn('status', [Invoice::STATUS_CANCELLED])
            ->get()
            ->filter(fn (Invoice $i) => $i->outstanding() > 0.009);

        $last = $customer->payments()->where('amount', '>', 0)->orderByDesc('payment_date')->orderByDesc('id')->first();

        return response()->json(['success' => true, 'data' => [
            'customer' => $customer->only(['id', 'name', 'phone']),
            'balance' => round((float) $customer->balance, 2),
            'credit_limit' => round((float) $customer->credit_limit, 2),
            'remaining_credit' => round((float) $customer->remaining_credit, 2),
            'over_credit_limit' => (float) $customer->credit_limit > 0
                && (float) $customer->balance > (float) $customer->credit_limit,
            'outstanding_total' => round($open->sum(fn (Invoice $i) => $i->outstanding()), 2),
            'open_invoices_count' => $open->count(),
            'overdue_invoices_count' => $open->filter(fn (Invoice $i) => $i->due_date && $i->due_date < now()->startOfDay())->count(),
            'last_payment' => $last ? [
                'amount' => round((float) $last->amount, 2),
                'date' => optional($last->payment_date)->toDateString(),
            ] : null,
        ]]);
    }

    /**
     * A sales rep sees only the customers they serve (ERP-16..18). Collectors,
     * drivers and cashiers handle the whole customer book, so they are not
     * scoped even when they also hold an employee record.
     */
    private function isRepScoped($user): bool
    {
        return $user->isSalesScoped() && ! $user->hasAnyRole(['collector', 'driver', 'cashier']);
    }

    /** @return array<int,int> */
    private function servedCustomerIds($user): array
    {
        $employeeId = $user->employee?->id;

        if (! $employeeId) {
            return [];
        }

        return Customer::servedBy($employeeId)->pluck('customers.id')->map(fn ($id) => (int) $id)->all();
    }

    /** Records that the app printed an invoice, so reprints are visible to the office. */
    public function printed(Request $request, Invoice $invoice): JsonResponse
    {
        $now = now();
        $invoice->forceFill([
            'first_printed_at' => $invoice->first_printed_at ?? $now,
            'last_printed_at' => $now,
            'print_count' => (int) $invoice->print_count + 1,
        ])->save();

        return response()->json(['success' => true, 'data' => [
            'invoice_id' => $invoice->id,
            'print_count' => $invoice->print_count,
            'first_printed_at' => $invoice->first_printed_at,
            'is_reprint' => $invoice->print_count > 1,
        ]]);
    }

    public function collect(Request $request, PaymentRecorder $payments): JsonResponse
    {
        $data = $request->validate([
            'invoice_id' => 'required|integer|exists:invoices,id',
            'amount' => 'required|numeric|min:0.01',
            'payment_method' => 'nullable|in:cash,card,bank_transfer,check',
            'reference' => 'nullable|string|max:100',
            'notes' => 'nullable|string|max:1000',
        ]);

        try {
            $payment = $payments->record(Invoice::findOrFail($data['invoice_id']), (float) $data['amount'], [
                'method' => $data['payment_method'] ?? Payment::METHOD_CASH,
                'reference' => $data['reference'] ?? null,
                'notes' => trim(($data['notes'] ?? '').' [تحصيل ميداني]'),
                'created_by' => $request->user()->id,
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'data' => null], 422);
        }

        return response()->json(['success' => true, 'data' => $payment], 201);
    }

    public function proof(Request $request, SalesOrder $salesOrder, SalesOrderWorkflowService $workflow): JsonResponse
    {
        $data = $request->validate([
            'recipient_name' => 'required|string|max:255',
            'signature' => 'nullable|image|max:4096',
            'photo' => 'nullable|image|max:8192',
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180|required_with:latitude',
            'notes' => 'nullable|string|max:1000',
        ]);

        $employee = $request->user()->employee;
        if (! $employee) {
            return response()->json(['success' => false, 'message' => 'حسابك غير مرتبط بموظف.', 'data' => null], 403);
        }
        if (! $request->hasFile('signature') && ! $request->hasFile('photo')) {
            return response()->json(['success' => false, 'message' => 'أرفق توقيع المستلم أو صورة التسليم.', 'data' => null], 422);
        }
        if (DeliveryProof::where('sales_order_id', $salesOrder->id)->exists()) {
            return response()->json(['success' => false, 'message' => 'سُجّل إثبات استلام لهذا الطلب مسبقاً.', 'data' => null], 422);
        }

        try {
            $workflow->transitionTo($salesOrder, SalesOrder::STATUS_DELIVERED, ['note' => 'تسليم مع إثبات استلام']);
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'data' => null], 422);
        }

        $proof = DeliveryProof::create([
            'sales_order_id' => $salesOrder->id,
            'employee_id' => $employee->id,
            'recipient_name' => $data['recipient_name'],
            'signature_path' => $request->hasFile('signature') ? $request->file('signature')->store('field/proofs/'.$salesOrder->id, 'public') : null,
            'photo_path' => $request->hasFile('photo') ? $request->file('photo')->store('field/proofs/'.$salesOrder->id, 'public') : null,
            'latitude' => $data['latitude'] ?? null,
            'longitude' => $data['longitude'] ?? null,
            'notes' => $data['notes'] ?? null,
            'delivered_at' => now(),
            'device_delivered_at' => $request->attributes->get('device_time'),
        ]);

        return response()->json(['success' => true, 'data' => $proof], 201);
    }
}
