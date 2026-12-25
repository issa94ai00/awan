<?php

namespace App\Observers;

use App\Models\AuditLog;
use App\Models\Product;
use App\Services\AuditService;

class ProductObserver
{
    private const IGNORED = ['updated_at', 'created_at'];

    public function created(Product $product): void
    {
        $this->safely(fn () => app(AuditService::class)->logCreate(
            $product, "Created product {$product->name_ar}", AuditLog::MODULE_PRODUCTS
        ));
    }

    public function updated(Product $product): void
    {
        $new = collect($product->getChanges())->except(self::IGNORED)->all();
        if (! $new) {
            return;
        }
        $old = collect($new)->map(fn ($v, $k) => $product->getOriginal($k))->all();
        $this->safely(fn () => app(AuditService::class)->logUpdate(
            $product, $old, $new, "Updated product {$product->name_ar}", AuditLog::MODULE_PRODUCTS
        ));
    }

    public function deleted(Product $product): void
    {
        $this->safely(fn () => app(AuditService::class)->logDelete(
            Product::class, $product->id, $product->getOriginal(),
            "Deleted product {$product->name_ar}", AuditLog::MODULE_PRODUCTS
        ));
    }

    /** Auditing must never break a product save. */
    private function safely(callable $fn): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
