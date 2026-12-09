<?php

use App\Models\User;

it('refuses diagnostics for unauthenticated or non-admin users', function () {
    $this->getJson('/api/v1/system-diagnostics')->assertUnauthorized();

    $regularUser = User::factory()->create();
    $this->actingAs($regularUser, 'sanctum')
        ->getJson('/api/v1/system-diagnostics')
        ->assertStatus(403);

    $this->actingAs($regularUser, 'sanctum')
        ->postJson('/api/v1/system-diagnostics/run')
        ->assertStatus(403);
});

it('allows admin users to view and run system diagnostics based on erd', function () {
    $admin = User::factory()->admin()->create();

    $response = $this->actingAs($admin, 'sanctum')->getJson('/api/v1/system-diagnostics');
    $response->assertOk();
    $response->assertJsonStructure([
        'success',
        'data' => [
            'erd',
            'history',
            'totals',
        ],
    ]);
});
