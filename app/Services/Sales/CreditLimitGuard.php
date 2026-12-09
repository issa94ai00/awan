<?php

namespace App\Services\Sales;

use App\Models\Customer;
use App\Models\User;
use App\Services\AuditService;

/**
 * Stops a credit sale that would push a customer past their credit limit.
 *
 * A limit of 0 or null means "no limit set". An admin or a user holding the
 * `credit.override` permission may approve the excess; every attempt, blocked
 * or approved, is written to the audit log.
 */
class CreditLimitGuard
{
    /**
     * @return ?string refusal message, or null when the sale may proceed
     */
    public function check(?int $customerId, float $unpaid, ?User $user = null, bool $override = false, ?string $document = null): ?string
    {
        if (! $customerId || $unpaid <= 0.009) {
            return null;
        }

        $customer = Customer::find($customerId);
        $limit = (float) ($customer?->credit_limit ?? 0);
        if (! $customer || $limit <= 0) {
            return null;
        }

        $projected = round((float) $customer->balance + $unpaid, 5);
        if ($projected - $limit <= 0.009) {
            return null;
        }

        $canOverride = $user && ($user->isAdmin() || $user->hasPermission('credit.override'));
        $approved = $override && $canOverride;

        app(AuditService::class)->log(
            $approved ? 'credit_limit_overridden' : 'credit_limit_blocked',
            'customer',
            $customer->id,
            sprintf('تجاوز حد الائتمان للعميل %s: الرصيد المتوقع %s من حد %s%s', $customer->name, $projected, $limit, $document ? " ({$document})" : ''),
            ['credit_limit' => $limit, 'balance' => (float) $customer->balance],
            ['projected_balance' => $projected, 'unpaid' => $unpaid],
            'sales',
            $user?->id
        );

        if ($approved) {
            return null;
        }

        return sprintf(
            'تجاوز حد الائتمان للعميل %s: الرصيد المتوقع %s أعلى من الحد %s. تحتاج الفاتورة موافقة مدير.',
            $customer->name,
            format_amount($projected),
            format_amount($limit)
        );
    }
}
