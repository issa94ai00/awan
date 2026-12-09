<?php

use App\Models\Product;
use App\Models\User;
use App\Models\WalletTransaction;
use Illuminate\Support\Facades\Route;

it('requires sign-in for the storefront endpoints', function () {
    $this->getJson('/api/v1/flutter/wishlist')->assertUnauthorized();
    $this->getJson('/api/v1/flutter/wallet/balance')->assertUnauthorized();
    $this->getJson('/api/v1/flutter/products/1/reviews')->assertUnauthorized();
});

it('does not route wallet charge', function () {
    expect(Route::has('api.flutter.wallet.charge'))->toBeFalse();

    $user = User::factory()->create();
    $status = $this->actingAs($user)
        ->postJson('/api/v1/flutter/wallet/charge', ['amount' => 100, 'payment_method' => 'card'])
        ->status();

    expect($status)->toBeIn([404, 405])
        ->and(WalletTransaction::where('user_id', $user->id)->count())->toBe(0);
});

it('derives the wallet balance from credits minus debits', function () {
    $user = User::factory()->create();
    WalletTransaction::create(['user_id' => $user->id, 'type' => 'credit', 'amount' => 50, 'description' => 't']);
    WalletTransaction::create(['user_id' => $user->id, 'type' => 'debit', 'amount' => 20, 'description' => 't']);
    WalletTransaction::create(['user_id' => User::factory()->create()->id, 'type' => 'credit', 'amount' => 999, 'description' => 'other']);

    $this->actingAs($user)->getJson('/api/v1/flutter/wallet/balance')
        ->assertOk()->assertJsonPath('data.balance', 30);
    $this->actingAs($user)->getJson('/api/v1/flutter/wallet/history')
        ->assertOk()->assertJsonCount(2, 'data.data');
});

it('keeps a wishlist per user', function () {
    $user = User::factory()->create();
    $product = Product::create(['name_ar' => 'صنف', 'name_en' => 'Item', 'slug' => 'item-w', 'price' => 10, 'is_active' => 1]);

    $this->actingAs($user)->postJson('/api/v1/flutter/wishlist', ['product_id' => $product->id])->assertSuccessful();
    $this->actingAs($user)->getJson('/api/v1/flutter/wishlist')->assertOk()
        ->assertJsonCount(1, 'data.wishlist_items');
    $this->actingAs(User::factory()->create())->getJson('/api/v1/flutter/wishlist')->assertOk()
        ->assertJsonCount(0, 'data.wishlist_items');
});
