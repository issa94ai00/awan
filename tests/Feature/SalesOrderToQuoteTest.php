<?php

use App\Models\Customer;
use App\Models\Product;
use App\Models\Quote;
use App\Models\SalesOrder;
use App\Models\User;

/**
 * A sales order can be copied back into a draft quote — once, and never from a
 * cancelled order.
 */
beforeEach(function () {
    $this->admin = User::factory()->admin()->create();
    $this->customer = Customer::create(['name' => 'عميل', 'phone' => '0999000333']);
    $this->product = Product::factory()->create(['price' => 50, 'name_ar' => 'خلاط']);
    $this->api = fn () => $this->actingAs($this->admin, 'sanctum');

    // A standalone order: convert a quote, then cut the link back to it.
    $this->makeOrder = function () {
        $quote = Quote::find(($this->api)()->postJson('/api/v1/quotes', [
            'customer_id' => $this->customer->id,
            'valid_until' => now()->addDays(10)->toDateString(),
            'items' => [['product_id' => $this->product->id, 'quantity' => 2, 'unit_price' => 50]],
        ])->json('data.id'));
        $quote->update(['status' => 'accepted', 'approval_status' => 'approved']);
        $order = SalesOrder::find(($this->api)()->postJson("/api/v1/quotes/{$quote->id}/convert-to-sales-order")->json('data.id'));
        $order->forceFill(['quote_id' => null])->save();

        return $order;
    };
});

test('an order becomes a draft quote with its lines and totals', function () {
    $order = ($this->makeOrder)();

    $res = ($this->api)()->postJson("/api/v1/sales-orders/{$order->id}/convert-to-quote")
        ->assertCreated()
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.customer_id', $order->customer_id);

    $quote = Quote::find($res->json('data.id'));
    expect((float) $quote->total)->toBe((float) $order->total)
        ->and($quote->items()->count())->toBe($order->items()->count())
        ->and($order->refresh()->quote_id)->toBe($quote->id);
});

test('a second conversion returns the existing quote', function () {
    $order = ($this->makeOrder)();
    $first = ($this->api)()->postJson("/api/v1/sales-orders/{$order->id}/convert-to-quote")->json('data.id');

    ($this->api)()->postJson("/api/v1/sales-orders/{$order->id}/convert-to-quote")
        ->assertStatus(409)
        ->assertJsonPath('data.id', $first);

    expect(Quote::count())->toBe(2);
});

test('a cancelled order cannot be converted', function () {
    $order = ($this->makeOrder)();
    $order->update(['status' => SalesOrder::STATUS_CANCELLED]);

    ($this->api)()->postJson("/api/v1/sales-orders/{$order->id}/convert-to-quote")->assertStatus(400);
});
