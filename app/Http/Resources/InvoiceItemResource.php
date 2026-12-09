<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class InvoiceItemResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'invoice_id' => $this->invoice_id,
            'product_id' => $this->product_id,
            // The size or colour sold, when the line is for one.
            'product_variant_id' => $this->product_variant_id,
            'product_name' => $this->product_name,
            // Where the line came off the shelf and the unit it was priced in.
            // The edit form restores both; without them a reopened invoice
            // lost its warehouses and units and saved them back empty.
            'warehouse_id' => $this->warehouse_id,
            'product_unit_id' => $this->product_unit_id,
            'unit_name' => $this->unit_name,
            'unit_multiplier' => $this->unit_multiplier !== null ? (float) $this->unit_multiplier : null,
            'quantity' => (int) $this->quantity,
            'unit_price' => (float) $this->unit_price,
            'discount' => (float) ($this->discount ?? 0),
            'tax_rate' => $this->tax_rate !== null ? (float) $this->tax_rate : null,
            'tax_amount' => (float) ($this->tax_amount ?? 0),
            'total_price' => (float) $this->total_price,
            // What one unit was actually paid at, after the invoice's
            // discounts and with its tax: what a return refunds.
            'refundable_unit_price' => $this->when(
                $this->resource->relationLoaded('invoice'),
                fn () => $this->resource->refundableUnitPrice()
            ),
            'notes' => $this->notes,

            // Product details (if loaded)
            'product' => $this->when($this->relationLoaded('product'), function () {
                return $this->product ? [
                    'id' => $this->product->id,
                    'name_ar' => $this->product->name_ar,
                    'name_en' => $this->product->name_en,
                    'sku' => $this->product->sku,
                    // Base unit, for lines saved without a unit_name.
                    'unit' => $this->product->unit,
                    'slug' => $this->product->slug,
                    'image_main' => image_url($this->product->image_main),
                ] : null;
            }),

            'variant' => $this->when($this->relationLoaded('variant'), function () {
                return $this->variant ? [
                    'id' => $this->variant->id,
                    'sku' => $this->variant->sku,
                    'barcode' => $this->variant->barcode,
                    'size' => $this->variant->size,
                    'color' => $this->variant->color,
                    'material' => $this->variant->material,
                    'label' => $this->variant->label,
                    // Extra [{label, value}] rows from the price list.
                    'specs' => $this->variant->specs ?? [],
                ] : null;
            }),

            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
