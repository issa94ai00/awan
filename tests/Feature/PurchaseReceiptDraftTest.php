<?php

use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;

beforeEach(function () {
    $mk = fn () => User::factory()->create([
        'is_admin' => true,
        'role_id' => Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'admin'])->id,
    ]);
    $this->admin = $mk();
    $this->other = $mk();
    $this->supplier = Supplier::create(['name' => 'مورّد', 'status' => 'active', 'balance' => 0]);
});

test('a draft can be saved, listed, resumed, updated and deleted', function () {
    $form = ['supplier_id' => $this->supplier->id, 'items' => [['product_id' => 1, 'quantity' => 2]]];

    $id = $this->actingAs($this->admin)->postJson('/api/v1/purchase-receipt-drafts', ['form' => $form])
        ->assertCreated()->json('data.id');

    $this->getJson('/api/v1/purchase-receipt-drafts')->assertOk()
        ->assertJsonPath('data.0.items_count', 1)
        ->assertJsonPath('data.0.supplier_name', 'مورّد');

    $this->getJson("/api/v1/purchase-receipt-drafts/$id")->assertOk()
        ->assertJsonPath('data.payload.supplier_id', $this->supplier->id);

    $this->putJson("/api/v1/purchase-receipt-drafts/$id", ['form' => ['items' => []]])
        ->assertOk()->assertJsonPath('data.items_count', 0);

    $this->deleteJson("/api/v1/purchase-receipt-drafts/$id")->assertOk();
    $this->getJson('/api/v1/purchase-receipt-drafts')->assertJsonCount(0, 'data');
});

test('drafts are private to their owner', function () {
    $id = $this->actingAs($this->admin)->postJson('/api/v1/purchase-receipt-drafts', ['form' => ['items' => []]])
        ->json('data.id');

    $this->actingAs($this->other)->getJson("/api/v1/purchase-receipt-drafts/$id")->assertNotFound();
    $this->getJson('/api/v1/purchase-receipt-drafts')->assertJsonCount(0, 'data');
});
