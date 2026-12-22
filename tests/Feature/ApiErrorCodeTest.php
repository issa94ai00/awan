<?php

namespace Tests\Feature;

use App\Support\ApiErrorCode;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ApiErrorCodeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // POST, like the idempotency tests: GET requests pass through visitor
        // tracking, which needs a table this in-memory test database lacks.

        Route::post('/api/_err/validation', fn () => request()->validate(['name' => 'required']));
        Route::post('/api/_err/forbidden', fn () => abort(403, 'no'));
        Route::post('/api/_err/missing', fn () => abort(404));
        Route::post('/api/_err/limited', fn () => abort(429));
        Route::post('/api/_err/boom', fn () => throw new \RuntimeException('boom'));
        Route::post('/api/_err/own-code', fn () => response()->json([
            'success' => false,
            'code' => 'session_revoked',
            'message' => 'x',
        ], 401));
        Route::post('/_err/forbidden', fn () => abort(403, 'no'));
    }

    public function test_status_maps_to_a_stable_code(): void
    {
        $this->assertSame('unauthenticated', ApiErrorCode::forStatus(401));
        // The 401 itself is left code-less by the hook; see bootstrap/app.php.
        $this->assertSame('forbidden', ApiErrorCode::forStatus(403));
        $this->assertSame('not_found', ApiErrorCode::forStatus(404));
        $this->assertSame('conflict', ApiErrorCode::forStatus(409));
        $this->assertSame('validation', ApiErrorCode::forStatus(422));
        $this->assertSame('upgrade_required', ApiErrorCode::forStatus(426));
        $this->assertSame('rate_limited', ApiErrorCode::forStatus(429));
        $this->assertSame('server_error', ApiErrorCode::forStatus(503));
        $this->assertSame('http_error', ApiErrorCode::forStatus(418));
    }

    public function test_validation_failure_is_coded_and_keeps_its_errors(): void
    {
        $this->postJson('/api/_err/validation')
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'validation')
            ->assertJsonStructure(['message', 'errors' => ['name']]);
    }

    public function test_forbidden_and_missing_are_coded(): void
    {
        $this->postJson('/api/_err/forbidden')->assertStatus(403)->assertJsonPath('code', 'forbidden');
        $this->postJson('/api/_err/missing')->assertStatus(404)->assertJsonPath('code', 'not_found');
    }

    public function test_rate_limit_is_coded(): void
    {
        $this->postJson('/api/_err/limited')->assertStatus(429)->assertJsonPath('code', 'rate_limited');
    }

    public function test_server_error_is_coded(): void
    {
        $this->postJson('/api/_err/boom')->assertStatus(500)->assertJsonPath('code', 'server_error');
    }

    public function test_a_plain_401_stays_code_less(): void
    {
        Route::post('/api/_err/plain-401', fn () => response()->json(['success' => false, 'message' => 'x'], 401));

        $this->postJson('/api/_err/plain-401')->assertStatus(401)->assertJsonMissingPath('code');
    }

    public function test_an_existing_code_is_not_overwritten(): void
    {
        $this->postJson('/api/_err/own-code')->assertStatus(401)->assertJsonPath('code', 'session_revoked');
    }

    public function test_non_api_paths_are_left_alone(): void
    {
        $this->postJson('/_err/forbidden')->assertStatus(403);
        $this->assertNull($this->postJson('/_err/forbidden')->json('code'));
    }
}
