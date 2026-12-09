<?php

namespace App\Http\Controllers\Api\Field;

use App\Http\Controllers\Controller;
use App\Http\Resources\CustomerResource;
use App\Models\Customer;
use App\Models\User;
use App\Rules\PhoneNumber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Customers for the field app.
 *
 * Creation has its own endpoint so the app's offline queue can replay "create
 * customer" before the order that needs it. Retried writes are made safe by the
 * Idempotency-Key header (see IdempotentRequest).
 */
class FieldCustomerController extends Controller
{
    /**
     * Opens a customer, or returns the one already on that phone number.
     * A rep may not take over a customer another rep serves.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'phone' => ['required', 'string', 'max:30', new PhoneNumber],
            'company' => 'nullable|string|max:255',
            'address' => 'nullable|string|max:1000',
            'city' => 'nullable|string|max:255',
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180|required_with:latitude',
        ]);

        $user = $request->user();
        $customer = Customer::where('phone', $validated['phone'])->first();

        if ($customer) {
            if (! $user->servesCustomer($customer->id)) {
                return $this->refuse('هذا العميل غير مسند إليك', 403);
            }

            return $this->ok($customer, 200);
        }

        // A customer a rep opens waits for a manager's approval (ERP-20).
        $needsApproval = $user->isSalesScoped();
        $customer = Customer::create($validated + ($needsApproval ? [
            'approval_status' => 'pending_approval',
            'approval_requested_by' => $user->id,
        ] : []));

        if ($needsApproval) {
            app(\App\Services\NotificationService::class)->sendToUsers(
                array_unique(array_merge(
                    app(\App\Services\NotificationService::class)->adminIds(),
                    User::whereHas('roles', fn ($q) => $q->where('name', 'manager'))->pluck('id')->all()
                )),
                'عميل جديد بانتظار الموافقة',
                sprintf('%s أضاف العميل %s.', $user->name, $customer->name),
                'info',
                ['customer_id' => $customer->id]
            );
        }

        // A customer a rep opens is theirs to serve from the first sale.
        if ($user->isSalesScoped() && $user->employee) {
            $customer->assignEmployee($user->employee->id);
        }

        return $this->ok($customer->fresh(), 201);
    }

    /** Saves where the customer is, for drivers to navigate to. */
    public function location(Request $request, Customer $customer): JsonResponse
    {
        if (! $request->user()->servesCustomer($customer->id)) {
            return $this->refuse('هذا العميل غير مسند إليك', 403);
        }

        $customer->update($request->validate([
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
        ]));

        return $this->ok($customer->fresh(), 200);
    }

    private function ok(Customer $customer, int $status): JsonResponse
    {
        return response()->json(['success' => true, 'data' => new CustomerResource($customer)], $status);
    }

    private function refuse(string $message, int $status): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message, 'data' => null], $status);
    }
}
