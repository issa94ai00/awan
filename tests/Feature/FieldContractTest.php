<?php

/**
 * docs/field-api-contract.md is generated from the routes and controller rules.
 * If this fails, a field route or rule changed: run `php artisan field:contract`
 * and commit the result so the app team sees the change.
 */
it('keeps the committed field API contract in step with the routes', function () {
    $this->artisan('field:contract', ['--check' => true])->assertSuccessful();
});

it('documents the headers the app must send', function () {
    $doc = file_get_contents(base_path('docs/field-api-contract.md'));

    expect($doc)->toContain('X-App-Version')
        ->toContain('X-Device-Time')
        ->toContain('Idempotency-Key')
        ->toContain('POST /field/orders`');
});
