<?php

use App\Models\User;
use App\Support\RateLimits;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Login and field limits (RateLimits). Every refusal is a 429 in the app's
 * envelope, with Retry-After, so the phone backs off instead of failing.
 */
function badLogin($test, string $email = 'nobody@example.test')
{
    return $test->postJson('/api/v1/auth/login', ['email' => $email, 'password' => 'wrong-password']);
}

it('stops password guessing on one account after the per-minute allowance', function () {
    for ($i = 0; $i < RateLimits::LOGIN_PER_ACCOUNT_AND_IP; $i++) {
        expect(badLogin($this)->getStatusCode())->not->toBe(429);
    }

    $blocked = badLogin($this);
    $blocked->assertStatus(429)
        ->assertJsonPath('code', 'rate_limited')
        ->assertJsonPath('success', false)
        ->assertJsonStructure(['message', 'retry_after']);
    expect($blocked->headers->get('Retry-After'))->not->toBeNull();
});

it('does not let one blocked account lock out another from the same address', function () {
    for ($i = 0; $i <= RateLimits::LOGIN_PER_ACCOUNT_AND_IP; $i++) {
        badLogin($this, 'target@example.test');
    }
    badLogin($this, 'target@example.test')->assertStatus(429);

    expect(badLogin($this, 'colleague@example.test')->getStatusCode())->not->toBe(429);
});

it('limits an account across addresses too', function () {
    for ($i = 0; $i < RateLimits::LOGIN_PER_ACCOUNT; $i++) {
        // A different address each time defeats the per-address limit, not this one.
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.'.intdiv($i, 250).'.'.($i % 250 + 1)])
            ->postJson('/api/v1/auth/login', ['email' => 'spread@example.test', 'password' => 'x']);
    }

    $this->withServerVariables(['REMOTE_ADDR' => '10.9.9.9'])
        ->postJson('/api/v1/auth/login', ['email' => 'spread@example.test', 'password' => 'x'])
        ->assertStatus(429);
});

it('still lets a correct login through while under the limit', function () {
    $user = User::factory()->create(['password' => bcrypt('right-password')]);

    $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'right-password'])
        ->assertOk();
});

it('throttles the customer login the same way', function () {
    for ($i = 0; $i < RateLimits::LOGIN_PER_ACCOUNT_AND_IP; $i++) {
        $this->postJson('/api/v1/customer/auth/login', ['email' => 'c@example.test', 'password' => 'x']);
    }

    $this->postJson('/api/v1/customer/auth/login', ['email' => 'c@example.test', 'password' => 'x'])->assertStatus(429);
});

it('throttles password changes per user', function () {
    $user = User::factory()->create();

    for ($i = 0; $i < RateLimits::SENSITIVE_PER_USER; $i++) {
        $this->actingAs($user, 'sanctum')->postJson('/api/v1/auth/change-password', [
            'current_password' => 'wrong', 'password' => 'new-password-1', 'password_confirmation' => 'new-password-1',
        ]);
    }

    $this->actingAs($user, 'sanctum')->postJson('/api/v1/auth/change-password', [
        'current_password' => 'wrong', 'password' => 'new-password-1', 'password_confirmation' => 'new-password-1',
    ])->assertStatus(429);
});

it('limits the field API per user and leaves other users alone', function () {
    $busy = User::factory()->create();
    $other = User::factory()->create();

    // Use up the busy user's allowance the way the throttle middleware keys it.
    $key = md5('field'.'field:'.$busy->id);
    for ($i = 0; $i < RateLimits::FIELD_PER_USER; $i++) {
        RateLimiter::hit($key, 60);
    }

    $this->actingAs($busy, 'sanctum')->getJson('/api/v1/field/me')
        ->assertStatus(429)->assertJsonPath('code', 'rate_limited');

    expect($this->actingAs($other, 'sanctum')->getJson('/api/v1/field/me')->getStatusCode())->not->toBe(429);
});

it('keeps the field allowance large enough for an offline queue replay', function () {
    // A phone back online after a day can replay dozens of writes at once.
    expect(RateLimits::FIELD_PER_USER)->toBeGreaterThanOrEqual(120);
});
